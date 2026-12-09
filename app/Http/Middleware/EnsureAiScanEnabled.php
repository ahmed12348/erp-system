<?php

namespace App\Http\Middleware;

use App\Services\AiService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * بيقفل مسارات «مسح فاتورة» و«مسح طلب» لما القراءة تكون مقفولة.
 *
 * **404 مش 403**: الميزة مقفولة على النظام كله، مش ممنوعة على
 * المستخدم ده. و403 بتقول «فيه حاجة هنا بس مش من حقك»، وده بيخلّي
 * الناس تسأل مين ياخد الصلاحية — والإجابة مفيش حد، الباب مقفول أصلاً.
 *
 * والقفل على المسح بس: المسودات اللي اتعملت قبل القفل مسارها في
 * `routes/erp.php` ومالهاش علاقة بالميزة دي — بتتفتح وتتأكّد عادي.
 */
class EnsureAiScanEnabled
{
    public function __construct(private readonly AiService $ai) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->ai->scanEnabled(), 404);

        return $next($request);
    }
}
