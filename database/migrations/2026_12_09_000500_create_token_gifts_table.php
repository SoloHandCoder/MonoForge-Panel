<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The ledger type this migration adds. */
    private const string GIFT = 'gift';

    public function up(): void
    {
        // Gift tokens: one row per gift, written in the same transaction as its two ledger rows.
        // `reference` is the sender's idempotency key, hashed; it is also the ledger reference.
        Schema::create('token_gifts', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('reference', 64)->unique();
            $table->unsignedInteger('sender_id')->nullable();
            $table->unsignedInteger('recipient_id')->nullable();
            // Kept so the admin log still names an account that was deleted later.
            $table->string('sender_username', 191);
            $table->string('recipient_username', 191);
            $table->unsignedBigInteger('tokens');
            $table->string('message', 140)->nullable();
            $table->unsignedBigInteger('sender_transaction_id')->nullable();
            $table->unsignedBigInteger('recipient_transaction_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('sender_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('recipient_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('sender_transaction_id')->references('id')->on('token_transactions')->nullOnDelete();
            $table->foreign('recipient_transaction_id')->references('id')->on('token_transactions')->nullOnDelete();
            // The daily limits sum a user's gifts of the last 24 hours.
            $table->index(['sender_id', 'created_at']);
            $table->index(['recipient_id', 'created_at']);
        });

        // Other migrations add ledger types too, so the enum is widened from what the database has
        // now rather than from a fixed list.
        $types = $this->ledgerTypes();
        if (! in_array(self::GIFT, $types, true)) {
            Schema::table('token_transactions', function (Blueprint $table) use ($types): void {
                $table->enum('type', [...$types, self::GIFT])->change();
            });
        }
    }

    public function down(): void
    {
        // Keep the gift ledger rows (balances depend on them) as admin adjustments, which is what
        // they are without gifts.
        DB::table('token_transactions')->where('type', self::GIFT)->update(['type' => 'admin_adjust']);

        $types = array_values(array_diff($this->ledgerTypes(), [self::GIFT]));
        Schema::table('token_transactions', function (Blueprint $table) use ($types): void {
            $table->enum('type', $types)->change();
        });

        Schema::dropIfExists('token_gifts');
    }

    /**
     * The values the ledger's type column allows now.
     *
     * @return list<string>
     */
    private function ledgerTypes(): array
    {
        $row = DB::selectOne(
            'SELECT COLUMN_TYPE AS column_type FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [DB::getTablePrefix().'token_transactions', 'type'],
        );
        $definition = is_object($row) && isset($row->column_type) && is_string($row->column_type) ? $row->column_type : '';

        preg_match_all("/'((?:[^']|'')*)'/", $definition, $matches);

        return array_values(array_map(static fn (string $value): string => str_replace("''", "'", $value), $matches[1]));
    }
};
