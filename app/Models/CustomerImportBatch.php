<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property int $created_by
 * @property string $source_name
 * @property string $source_type
 * @property string $storage_path
 * @property string $source_checksum
 * @property string $policy_version
 * @property string $status
 * @property string|null $sheet_name
 * @property int|null $header_row
 * @property string $manifest_hash
 * @property array{total:int,ready:int,deferred:int,conflict:int,identical_retry:int,prepared?:array{agreed:int,to_decide:int,arrears_total:string,to_check:int}} $summary
 * @property string|null $error_code
 */
class CustomerImportBatch extends Model
{
    use HasUuids;

    protected $fillable = [
        'id', 'created_by', 'source_name', 'source_type', 'storage_path',
        'source_checksum', 'policy_version', 'status', 'sheet_name', 'header_row',
        'manifest_hash', 'summary', 'error_code',
    ];

    protected $hidden = ['storage_path'];

    protected function casts(): array
    {
        return ['summary' => 'array', 'header_row' => 'integer'];
    }

    /** @return HasMany<CustomerImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(CustomerImportRow::class, 'batch_id');
    }
}
