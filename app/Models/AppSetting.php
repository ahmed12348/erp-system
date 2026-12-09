<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * مفتاح إعداد واحد على مستوى النظام.
 *
 * السطر بيتكتب أول ما المدير يلمس المفتاح من الشاشة. قبل كده مفيش
 * سطر أصلاً، والقراءة بترجع الافتراضي اللي في `config` — فنظام لسه
 * متنصّب بيشتغل من غير ما حد يفتح شاشة الإعدادات.
 */
class AppSetting extends Model
{
    protected $fillable = ['key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }
}
