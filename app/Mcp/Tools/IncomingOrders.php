<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Models\IncomingOrder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[Title('الطلبات الواردة')]
#[Description('صندوق الطلبات الواردة: صور الطلبات اللي بعتها التجار ولسه محدش عملها طلب تحضير. بترجّع العدد والحالة (جديد، قيد التنفيذ، تم، ملغي)، ومين ماسك كل ورقة، والمستعجل منها. استعملها في أسئلة زي «فيه كام طلب وارد لسه ما اتعملش؟» أو «مين ماسك الطلبات الواردة؟». مفيش أصناف ولا كميات ولا أسعار على الورقة دي — هي صورة بس.')]
class IncomingOrders extends Tool
{
    use FormatsErpData;

    public function handle(Request $request): Response
    {
        $status = (string) $request->get('status');
        $limit = (int) ($request->get('limit') ?: 10);

        $orders = IncomingOrder::query()
            ->with(['customer:id,name', 'user:id,name', 'claimer:id,name'])
            ->when(
                isset(IncomingOrder::STATUS_LABELS[$status]),
                fn (Builder $query) => $query->where('status', $status)
            )
            /*
             * الافتراضي هو **اللي لسه ما اتعملش** مش كل الصندوق.
             *
             * السؤال اللي بيتسأل في الواقع هو «فاضل كام؟»، واللي
             * اتعمل خلاص بقى طلب تحضير وله أدواته — فعرضه هنا بيطوّل
             * الرد من غير ما يضيف حاجة.
             */
            ->when(
                $status === '' || $status === 'pending',
                fn (Builder $query) => $query->pending()
            )
            ->orderByRaw('case when priority = ? then 0 else 1 end', [IncomingOrder::PRIORITY_URGENT])
            ->latest('id')
            ->limit($limit)
            ->get();

        $pending = IncomingOrder::query()->pending()->count();
        $fresh = IncomingOrder::query()->where('status', IncomingOrder::STATUS_NEW)->count();
        $urgent = IncomingOrder::query()->pending()
            ->where('priority', IncomingOrder::PRIORITY_URGENT)
            ->count();

        if ($orders->isEmpty()) {
            return Response::text($status === '' || $status === 'pending'
                ? 'مفيش ولا طلب وارد مستني — الصندوق فاضي.'
                : 'مفيش طلبات واردة بالحالة دي.');
        }

        $rows = $orders->map(fn (IncomingOrder $order): array => [
            '#'.$order->id,
            $order->customer?->name ?? 'من غير تاجر',
            $order->priorityLabel(),
            $order->statusLabel(),
            $order->claimer?->name ?? '—',
            $order->user?->name ?? '—',
            $order->created_at?->toDateString() ?? '—',
        ])->all();

        $headline = sprintf(
            'فيه %d طلب وارد لسه ما اتعملش — منهم %d محدش فتحه%s.',
            $pending,
            $fresh,
            $urgent > 0 ? "، و{$urgent} مستعجل" : '',
        );

        return Response::text(
            $headline."\n\n"
            .$this->table(
                ['الرقم', 'التاجر', 'الأولوية', 'الحالة', 'ماسكه', 'رفعه', 'التاريخ'],
                $rows
            )
        );
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()
                ->description('الحالة: new جديد، in_progress قيد التنفيذ، done اتعمل، cancelled ملغي، أو pending لكل اللي لسه ما اتعملش. الافتراضي pending.')
                ->enum(['new', 'in_progress', 'done', 'cancelled', 'pending']),
            'limit' => $schema->integer()
                ->description('عدد الطلبات اللي ترجع (الافتراضي 10).')
                ->min(1)
                ->max(50),
        ];
    }
}
