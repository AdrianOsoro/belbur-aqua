<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One opening of a statement link: when, from which address (a keyed hash only), and what (the page or the PDF).
 *
 * @property int $id
 * @property int $statement_link_id
 * @property Carbon $viewed_at
 * @property string $ip_hash
 * @property string $what
 */
class StatementLinkView extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['viewed_at' => 'datetime'];
    }
}
