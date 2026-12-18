<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\CrmCustomer;
use App\Models\DailyTask;
use App\Models\DailyTaskMessage;
use App\Models\MasterSku;
use App\Models\OmnichannelOrder;
use App\Models\SyncLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Pencarian gabungan dari kotak cari di atas: NOT, chat NOT, pesanan,
 * pelanggan, produk (dan log sinkron untuk Administrator). Hasil mengikuti
 * hak akses peran; nominal uang tidak ikut ditampilkan.
 */
class SearchController extends Controller
{
    private const PER_GROUP = 5;

    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $q = trim(Str::limit((string) $request->query('q', ''), 80, ''));

        if (mb_strlen($q) < 2) {
            return response()->json(['query' => $q, 'groups' => []]);
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q).'%';
        $role = $user->userRole();
        $groups = [];

        if ($role !== UserRole::Administrator) {
            $groups[] = $this->tasks($like, $user);
            $groups[] = $this->taskMessages($like, $user);
            $groups[] = $this->orders($like, $q);
            $groups[] = $this->customers($like);
        }

        $groups[] = $this->products($like);

        if ($role === UserRole::Administrator) {
            $groups[] = $this->teamRoomMessages($like);
            $groups[] = $this->syncLogs($like);
        }

        return response()->json([
            'query' => $q,
            'groups' => array_values(array_filter($groups, fn (array $g): bool => $g['items'] !== [])),
        ]);
    }

    /** @return array{key: string, label: string, more: ?string, items: list<array<string, mixed>>} */
    private function group(string $key, string $label, ?string $more, array $items): array
    {
        return ['key' => $key, 'label' => $label, 'more' => $more, 'items' => $items];
    }

    private function tasks(string $like, User $user): array
    {
        $items = DailyTask::query()
            ->with('assignee:id,name')
            ->visibleTo($user)
            ->regular()
            ->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('description', 'like', $like))
            ->latest('updated_at')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (DailyTask $t): array => [
                'title' => $t->title,
                'subtitle' => 'Untuk '.($t->assignee?->name ?? 'Semua Karyawan').' · '.$t->status->label().' · '.$t->task_date->format('d M Y'),
                'href' => "/tasks?task={$t->id}",
            ])
            ->all();

        return $this->group('tasks', 'NOT', '/tasks', $items);
    }

    private function taskMessages(string $like, User $user): array
    {
        $items = DailyTaskMessage::query()
            ->with(['task:id,title,is_system_room', 'sender:id,name'])
            ->whereHas('task', fn ($t) => $t->visibleTo($user))
            ->where(fn ($w) => $w->where('message', 'like', $like)->orWhere('attachment_name', 'like', $like))
            ->latest('id')
            ->limit(self::PER_GROUP)
            ->get()
            ->filter(fn (DailyTaskMessage $m): bool => $m->task !== null)
            ->map(fn (DailyTaskMessage $m): array => [
                'title' => Str::limit((string) ($m->message ?: $m->attachment_name ?: 'Lampiran'), 90),
                'subtitle' => ($m->sender?->name ?? 'Pengguna').' di "'.Str::limit($m->task->title, 40).'" · '.$m->created_at?->timezone('Asia/Jakarta')->format('d M Y H:i'),
                'href' => "/tasks?task={$m->daily_task_id}",
            ])
            ->values()
            ->all();

        return $this->group('messages', 'Chat NOT', null, $items);
    }

    private function teamRoomMessages(string $like): array
    {
        $items = DailyTaskMessage::query()
            ->with(['task:id,title,is_system_room', 'sender:id,name'])
            ->whereHas('task', fn ($t) => $t->where('is_system_room', true))
            ->where(fn ($w) => $w->where('message', 'like', $like)->orWhere('attachment_name', 'like', $like))
            ->latest('id')
            ->limit(self::PER_GROUP)
            ->get()
            ->filter(fn (DailyTaskMessage $m): bool => $m->task !== null)
            ->map(fn (DailyTaskMessage $m): array => [
                'title' => Str::limit((string) ($m->message ?: $m->attachment_name ?: 'Lampiran'), 90),
                'subtitle' => ($m->sender?->name ?? 'Pengguna').' di Update Tim · '.$m->created_at?->timezone('Asia/Jakarta')->format('d M Y H:i'),
                'href' => '/update-tim',
            ])
            ->values()
            ->all();

        return $this->group('messages', 'Chat Semua Orang', '/update-tim', $items);
    }

    private function orders(string $like, string $q): array
    {
        $items = OmnichannelOrder::query()
            ->with('channel:id,name')
            ->where(fn ($w) => $w->where('order_number', 'like', $like)
                ->orWhere('external_order_id', 'like', $like)
                ->orWhere('buyer_name', 'like', $like)
                ->orWhere('airwaybill_number', 'like', $like))
            ->latest('ordered_at')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (OmnichannelOrder $o): array => [
                'title' => $o->order_number.($o->buyer_name ? " · {$o->buyer_name}" : ''),
                'subtitle' => ($o->channel?->name ?? 'Toko').' · '.($o->status_unified?->label() ?? (string) $o->status_raw).($o->ordered_at ? ' · '.$o->ordered_at->timezone('Asia/Jakarta')->format('d M Y') : ''),
                'href' => "/orders/{$o->id}",
            ])
            ->all();

        return $this->group('orders', 'Pesanan', '/orders?search='.urlencode($q), $items);
    }

    private function customers(string $like): array
    {
        $items = CrmCustomer::query()
            ->where(fn ($w) => $w->where('name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('phone_normalized', 'like', $like)
                ->orWhere('member_no', 'like', $like))
            ->orderByDesc('last_order_at')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (CrmCustomer $c): array => [
                'title' => $c->name ?: ($c->email ?: 'Pelanggan'),
                'subtitle' => trim(($c->city ?: '').' · '.$c->orders_count.' pesanan', ' ·'),
                'href' => "/customers/{$c->id}",
            ])
            ->all();

        return $this->group('customers', 'Pelanggan', null, $items);
    }

    private function products(string $like): array
    {
        $items = MasterSku::query()
            ->where(fn ($w) => $w->where('sku', 'like', $like)
                ->orWhere('name', 'like', $like)
                ->orWhere('product_name', 'like', $like)
                ->orWhere('accurate_code', 'like', $like)
                ->orWhere('barcode', 'like', $like))
            ->orderByDesc('is_active')
            ->orderBy('sku')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (MasterSku $s): array => [
                'title' => "{$s->sku} · {$s->name}",
                'subtitle' => 'Stok gudang '.number_format((int) $s->stock_on_hand, 0, ',', '.').($s->is_active ? '' : ' · nonaktif'),
                'href' => '/inventory?search='.urlencode($s->sku),
            ])
            ->all();

        return $this->group('products', 'Produk', null, $items);
    }

    private function syncLogs(string $like): array
    {
        $items = SyncLog::query()
            ->where(fn ($w) => $w->where('topic', 'like', $like)
                ->orWhere('message', 'like', $like)
                ->orWhere('external_id', 'like', $like))
            ->latest('id')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (SyncLog $l): array => [
                'title' => Str::limit((string) ($l->message ?: $l->topic), 90),
                'subtitle' => $l->topic.' · '.$l->status.' · '.$l->created_at?->timezone('Asia/Jakarta')->format('d M Y H:i'),
                'href' => '/sync-logs?search='.urlencode((string) ($l->external_id ?: $l->topic)),
            ])
            ->all();

        return $this->group('sync', 'Log Sinkron', null, $items);
    }
}
