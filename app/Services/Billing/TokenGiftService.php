<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Billing;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Exceptions\Billing\TokenGiftException;
use Pterodactyl\Models\Billing\TokenGift;
use Pterodactyl\Models\Billing\TokenTransaction;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Friends\FriendService;
use Pterodactyl\Services\Notices\NoticeService;

/**
 * Sends tokens from one player's wallet to another's (the `token-gifts` feature).
 *
 * Both users' rows are locked in the order of their IDs, so two gifts between the same players in
 * opposite directions wait for each other instead of deadlocking. Under those locks the service
 * checks the limits of the last 24 hours and the sender's balance, then writes the debit, the
 * credit and the gift row in one transaction. The sender's idempotency key (hashed, unique in
 * the database) makes a repeated request return the gift it already sent.
 *
 * A gift is final, like every token: it is never refunded or taken back by the panel.
 */
class TokenGiftService
{
    /** How many recent gifts a player's wallet lists. */
    public const int RECENT = 10;

    public function __construct(
        private readonly TokenWallet $wallet,
        private readonly FriendService $friends,
        private readonly NoticeService $notices,
    ) {}

    /** The gift reference of a sender's idempotency key, hashed so the key never reaches the database. */
    public static function reference(User $sender, string $idempotencyKey): string
    {
        return 'gift-'.mb_substr(hash('sha256', 'gift:'.$sender->id.':'.$idempotencyKey), 0, 40);
    }

    /**
     * A message as it is stored: one line of plain text without control characters, at most
     * 140 characters; null when nothing is left.
     */
    public static function cleanMessage(?string $message): ?string
    {
        $message = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', (string) $message);
        $message = mb_trim((string) preg_replace('/\s+/u', ' ', $message));

        return $message === '' ? null : mb_substr($message, 0, TokenGift::MESSAGE_LENGTH);
    }

    /**
     * Sends a gift. A gift that was already sent with this idempotency key is returned as it is
     * (its `wasRecentlyCreated` is false) and nothing is charged again.
     *
     * @throws TokenGiftException when the gift is not allowed
     */
    public function send(User $sender, string $username, int $tokens, ?string $message, string $idempotencyKey, ?string $ip): TokenGift
    {
        $reference = self::reference($sender, $idempotencyKey);
        if (($sent = $this->sent($sender, $reference)) instanceof TokenGift) {
            return $sent;
        }

        $recipient = $this->recipient($sender, $username);
        $this->assertAllowed($sender, $recipient, $tokens, $ip);
        $message = self::cleanMessage($message);

        try {
            $gift = DB::transaction(fn (): TokenGift => $this->transfer($sender, $recipient, $tokens, $message, $reference));
        } catch (UniqueConstraintViolationException $uniqueConstraintViolationException) {
            // The same key won a moment earlier through another connection.
            return $this->sent($sender, $reference) ?? throw $uniqueConstraintViolationException;
        }

        if ($gift->wasRecentlyCreated) {
            $this->notify($gift, $recipient);
        }

        return $gift;
    }

    /**
     * What the sender may still send in the next 24 hours: null for no limit.
     *
     * @return array{sent_tokens: int, sent_gifts: int, remaining_tokens: int|null, remaining_gifts: int|null}
     */
    public function usage(User $sender): array
    {
        [$tokens, $gifts] = $this->sentToday($sender);
        $dailyTokens = GiftSettings::dailyTokens();
        $dailyGifts = GiftSettings::dailyGifts();

        return [
            'sent_tokens' => $tokens,
            'sent_gifts' => $gifts,
            'remaining_tokens' => $dailyTokens === 0 ? null : max(0, $dailyTokens - $tokens),
            'remaining_gifts' => $dailyGifts === 0 ? null : max(0, $dailyGifts - $gifts),
        ];
    }

    /** Why the user cannot send gifts at all right now (the account is too new), or null. */
    public function accountProblem(User $sender): ?string
    {
        $days = GiftSettings::minAccountAgeDays();
        $created = $sender->created_at instanceof CarbonImmutable ? $sender->created_at : CarbonImmutable::now();
        $from = $created->addDays($days);

        if ($days === 0 || $from->isPast()) {
            return null;
        }

        return sprintf('Accounts can send gifts once they are %d %s old. Yours can from %s.', $days, $days === 1 ? 'day' : 'days', $from->toFormattedDayDateString());
    }

    /**
     * The user's latest gifts, sent and received.
     *
     * @return list<TokenGift>
     */
    public function recent(User $user): array
    {
        return array_values(TokenGift::query()
            ->where(fn (Builder $query): Builder => $query->where('sender_id', $user->id)->orWhere('recipient_id', $user->id))
            ->latest('id')
            ->limit(self::RECENT)
            ->get()
            ->all());
    }

    private function sent(User $sender, string $reference): ?TokenGift
    {
        return TokenGift::query()->where('reference', $reference)->where('sender_id', $sender->id)->first();
    }

    /**
     * @throws TokenGiftException
     */
    private function recipient(User $sender, string $username): User
    {
        $username = mb_strtolower(mb_trim($username));
        $recipient = $username === '' ? null : User::query()->where('username', $username)->first();

        throw_unless($recipient instanceof User, TokenGiftException::refused('No player has that username.'));
        throw_if($recipient->id === $sender->id, TokenGiftException::refused('You cannot send a gift to yourself.'));

        return $recipient;
    }

    /**
     * The checks that do not depend on other gifts: the amount, the sender's account age, the
     * friends-only rule and the network rule.
     *
     * @throws TokenGiftException
     */
    private function assertAllowed(User $sender, User $recipient, int $tokens, ?string $ip): void
    {
        $min = GiftSettings::minTokens();
        $max = GiftSettings::maxTokens();
        throw_if($tokens < $min || $tokens > $max, TokenGiftException::refused(sprintf('A gift is %s to %s tokens.', number_format($min), number_format($max))));

        $problem = $this->accountProblem($sender);
        throw_if($problem !== null, TokenGiftException::refused((string) $problem));

        throw_if(
            GiftSettings::friendsOnly() && ! $this->friends->areFriends($sender, $recipient),
            TokenGiftException::refused('Gifts can only go to your friends.'),
        );

        if (GiftSettings::blockSameNetwork()) {
            $theirs = User::query()->whereKey($recipient->id)->value('signup_subnet_hash');
            $ours = array_filter([User::query()->whereKey($sender->id)->value('signup_subnet_hash'), TrialFingerprint::subnet($ip)], is_string(...));

            throw_if(
                is_string($theirs) && in_array($theirs, $ours, true),
                TokenGiftException::refused('Gifts cannot go to an account that signed up from your network.'),
            );
        }
    }

    /**
     * Runs inside the transaction: locks both users, checks the limits and the balance, and
     * writes the two ledger rows and the gift.
     *
     * @throws TokenGiftException
     */
    private function transfer(User $sender, User $recipient, int $tokens, ?string $message, string $reference): TokenGift
    {
        $balances = $this->lock($sender, $recipient);

        // A request with the same key that waited for the locks finds the gift sent.
        if (($sent = $this->sent($sender, $reference)) instanceof TokenGift) {
            return $sent;
        }

        [$sentTokens, $sentGifts] = $this->sentToday($sender);
        $dailyGifts = GiftSettings::dailyGifts();
        throw_if(
            $dailyGifts > 0 && $sentGifts >= $dailyGifts,
            TokenGiftException::refused(sprintf('You can send %d %s in 24 hours. Try again later.', $dailyGifts, $dailyGifts === 1 ? 'gift' : 'gifts')),
        );

        $dailyTokens = GiftSettings::dailyTokens();
        throw_if(
            $dailyTokens > 0 && $sentTokens + $tokens > $dailyTokens,
            TokenGiftException::refused(sprintf('You can send %s more tokens as gifts in the next 24 hours.', number_format(max(0, $dailyTokens - $sentTokens)))),
        );

        $dailyReceived = GiftSettings::dailyReceivedTokens();
        throw_if(
            $dailyReceived > 0 && $this->receivedToday($recipient) + $tokens > $dailyReceived,
            TokenGiftException::refused(sprintf('%s cannot receive that many gifted tokens today. Try a smaller gift or later.', $recipient->username)),
        );

        $balance = $balances[$sender->id] ?? 0;
        throw_if($balance < $tokens, TokenGiftException::refused(sprintf('This gift needs %s tokens, but your balance is %s tokens.', number_format($tokens), number_format($balance))));

        $debit = $this->wallet->debit($sender, $tokens, TokenTransaction::TYPE_GIFT, 'Gift to '.$recipient->username, TokenGift::LEDGER_REFERENCE, $reference, ['recipient_id' => $recipient->id]);
        $credit = $this->wallet->credit($recipient, $tokens, TokenTransaction::TYPE_GIFT, 'Gift from '.$sender->username, TokenGift::LEDGER_REFERENCE, $reference, ['sender_id' => $sender->id]);

        return TokenGift::query()->create([
            'reference' => $reference,
            'sender_id' => $sender->id,
            'recipient_id' => $recipient->id,
            'sender_username' => $sender->username,
            'recipient_username' => $recipient->username,
            'tokens' => $tokens,
            'message' => $message,
            'sender_transaction_id' => $debit->id,
            'recipient_transaction_id' => $credit->id,
        ]);
    }

    /**
     * Locks both users' rows, the lower ID first, and returns their balances by ID.
     *
     * @return array<int, int>
     */
    private function lock(User $sender, User $recipient): array
    {
        $ids = [$sender->id, $recipient->id];
        sort($ids);

        $balances = [];
        foreach ($ids as $id) {
            $balance = User::query()->whereKey($id)->lockForUpdate()->value('token_balance');
            $balances[$id] = is_numeric($balance) ? (int) $balance : 0;
        }

        return $balances;
    }

    /**
     * The tokens and the number of gifts the user sent in the last 24 hours.
     *
     * @return array{int, int}
     */
    private function sentToday(User $sender): array
    {
        $row = TokenGift::query()
            ->where('sender_id', $sender->id)
            ->where('created_at', '>', CarbonImmutable::now()->subDay())
            ->selectRaw('COALESCE(SUM(tokens), 0) AS tokens, COUNT(*) AS gifts')
            ->toBase()
            ->first();

        return [
            is_object($row) && is_numeric($row->tokens ?? null) ? (int) $row->tokens : 0,
            is_object($row) && is_numeric($row->gifts ?? null) ? (int) $row->gifts : 0,
        ];
    }

    /** The gifted tokens the user received in the last 24 hours. */
    private function receivedToday(User $recipient): int
    {
        $sum = TokenGift::query()
            ->where('recipient_id', $recipient->id)
            ->where('created_at', '>', CarbonImmutable::now()->subDay())
            ->sum('tokens');

        return (int) $sum;
    }

    private function notify(TokenGift $gift, User $recipient): void
    {
        $body = sprintf('%s sent you %s %s.', $gift->sender_username, number_format($gift->tokens), $gift->tokens === 1 ? 'token' : 'tokens');
        if ($gift->message !== null) {
            $body .= ' Their message: "'.$gift->message.'"';
        }

        $this->notices->notify($recipient, 'success', 'You got a gift', $body, null, 'Open wallet', '/account/wallet');
    }
}
