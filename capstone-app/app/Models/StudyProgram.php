<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class StudyProgram extends Model
{
    protected $fillable = ['code', 'name'];

    /** @return Collection<string, string> kode => nama program studi (dibaca sekali per request) */
    public static function namesByCode(): Collection
    {
        return once(fn () => self::query()->pluck('name', 'code'));
    }
}
