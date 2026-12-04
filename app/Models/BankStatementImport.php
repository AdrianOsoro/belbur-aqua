<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One uploaded bank statement file. Its lines are kept once in bank_statement_lines (lines_new of lines_read
 * were not already there from an earlier statement).
 *
 * @property int $id
 * @property int $bank_account_id
 * @property string $file_name
 * @property string $format
 * @property Carbon $first_date
 * @property Carbon $last_date
 * @property numeric-string $opening_balance
 * @property numeric-string $closing_balance
 * @property int $lines_read
 * @property int $lines_new
 * @property int $uploaded_by
 * @property string|null $sha256 the file's SHA-256 (hex), to refuse the very same file twice
 * @property Carbon $created_at
 */
class BankStatementImport extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['first_date' => 'date', 'last_date' => 'date', 'opening_balance' => 'decimal:2', 'closing_balance' => 'decimal:2'];
    }

    /** @return BelongsTo<BankAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
