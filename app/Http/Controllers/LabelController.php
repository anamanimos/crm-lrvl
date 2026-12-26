<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Label;
use App\Services\WaGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class LabelController extends Controller
{
    public function index()
    {
        $labels = Label::whereNotNull('wa_label_id')
            ->withCount('customers')
            ->orderBy('order_index', 'asc')
            ->orderBy('name', 'asc')
            ->get();

        return view('labels.index', compact('labels'));
    }

    public function sync(Request $request, WaGateway $waGateway)
    {
        try {
            $res = $waGateway->getLabels();

            if (!($res['success'] ?? false)) {
                $msg = $res['data']['message'] ?? $res['error'] ?? 'Gagal mengambil daftar label dari WhatsApp API.';
                return redirect()->route('admin.labels.index')->with('error', $msg);
            }

            $items = $waGateway->extractListItems($res['data'] ?? []);
            $syncedWaIds = [];

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $waLabelId = $item['id'] ?? $item['label_id'] ?? $item['wa_label_id'] ?? null;
                if (!$waLabelId) {
                    continue;
                }

                $waLabelId = (string) $waLabelId;
                $syncedWaIds[] = $waLabelId;

                $name = $item['name'] ?? $item['label_name'] ?? $item['title'] ?? ('Label #' . $waLabelId);
                $color = Label::colorFromIndex($item['color'] ?? $item['color_index'] ?? null);
                $orderIndex = (int) ($item['order_index'] ?? $item['order'] ?? 0);
                $predefinedId = isset($item['predefined_id']) ? (string) $item['predefined_id'] : null;

                Label::updateOrCreate(
                    ['wa_label_id' => $waLabelId],
                    [
                        'name' => $name,
                        'color' => $color,
                        'is_active' => (bool) ($item['is_active'] ?? true),
                        'order_index' => $orderIndex,
                        'predefined_id' => $predefinedId,
                    ]
                );
            }

            // Purge stale/local-only labels that are no longer on WhatsApp Business
            $staleQuery = Label::where(function ($q) use ($syncedWaIds) {
                $q->whereNull('wa_label_id');
                if (!empty($syncedWaIds)) {
                    $q->orWhereNotIn('wa_label_id', $syncedWaIds);
                }
            });

            $staleLabels = $staleQuery->get();
            foreach ($staleLabels as $stale) {
                $stale->customers()->detach();
                $stale->delete();
            }

            $syncedCount = count($syncedWaIds);
            $purgedCount = $staleLabels->count();

            return redirect()->route('admin.labels.index')->with(
                'success',
                "Sinkronisasi selesai: {$syncedCount} label WhatsApp tersinkron, {$purgedCount} label lokal/usang dihapus."
            );
        } catch (\Throwable $e) {
            Log::error('Gagal sinkronisasi label WhatsApp: ' . $e->getMessage());
            return redirect()->route('admin.labels.index')->with('error', 'Gagal sinkronisasi label: ' . $e->getMessage());
        }
    }
}
