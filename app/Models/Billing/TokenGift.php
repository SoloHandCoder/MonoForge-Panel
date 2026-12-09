<?php

declare(strict_types=1);

namespace Pterodactyl\Models\Billing;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Model;
use Pterodactyl\Models\User;

/**
 * Tokens one player sent another, written by TokenGiftService in the same transaction as the
 * debit and the credit it points to. Rows are never changed: a gift is final.
 *
 * @property int $id
 * @property string $reference the sender's idempotency key, hashed; also the ledger reference of both rows
 * @property int|null $sender_id
 * @property int|null $recipient_id
 * @property string $sender_username the sender's username when the gift was sent
 * @property string $recipient_username the recipient's username when the gift was sent
 * @property int $tokens
 * @property string|null $message plain text, at most 140 characters
 * @property int|null $sender_transaction_id
 * @property int|null $recipient_transaction_id
 * @property CarbonImmutable $created_at
 * @property User|null $sender
 * @property User|null $recipient
 */
#[Fillable([
    'reference',
    'sender_id',
    'recipient_id',
    'sender_username',
    'recipient_username',
    'tokens',
    'message',
    'sender_transaction_id',
    'recipient_transaction_id',
])]
#[RouteKey('id')]
#[Table(name: 'token_gifts')]
class TokenGift extends Model
{
    public const string RESOURCE_NAME = 'token_gift';

    /** The reference type of a gift's two ledger rows. */
    public const string LEDGER_REFERENCE = 'token_gift';

    /** The longest message a gift may carry. */
    public const int MESSAGE_LENGTH = 140;

    public const null UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sender_id' => 'integer',
            'recipient_id' => 'integer',
            'tokens' => 'integer',
            'sender_transaction_id' => 'integer',
            'recipient_transaction_id' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    /**
     * The gift as one player sees it: sent or received, and the other player's username.
     *
     * @return array{id: int, direction: 'sent'|'received', username: string, tokens: int, message: string|null, created_at: string}
     */
    public function toPlayerArray(User $viewer): array
    {
        $sent = $this->sender_id === $viewer->id;

        return [
            'id' => $this->id,
            'direction' => $sent ? 'sent' : 'received',
            'username' => $sent ? $this->recipient_username : $this->sender_username,
            'tokens' => $this->tokens,
            'message' => $this->message,
            'created_at' => $this->created_at->toAtomString(),
        ];
    }

    /**
     * The gift in the admin log.
     *
     * @return array{id: int, sender: array{id: int|null, username: string, email: string|null}, recipient: array{id: int|null, username: string, email: string|null}, tokens: int, message: string|null, created_at: string}
     */
    public function toAdminArray(): array
    {
        return [
            'id' => $this->id,
            'sender' => ['id' => $this->sender_id, 'username' => $this->sender_username, 'email' => $this->sender?->email],
            'recipient' => ['id' => $this->recipient_id, 'username' => $this->recipient_username, 'email' => $this->recipient?->email],
            'tokens' => $this->tokens,
            'message' => $this->message,
            'created_at' => $this->created_at->toAtomString(),
        ];
    }
}
