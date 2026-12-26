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
            $result = $waGateway->syncLabelsToDb();

            if (!($result['success'] ?? false)) {
                return redirect()->route('admin.labels.index')->with('error', $result['message']);
            }

            return redirect()->route('admin.labels.index')->with(
                'success',
                "Sinkronisasi selesai: {$result['synced']} label WhatsApp tersinkron, {$result['purged']} label lokal/usang dihapus."
            );
        } catch (\Throwable $e) {
            Log::error('Gagal sinkronisasi label WhatsApp: ' . $e->getMessage());
            return redirect()->route('admin.labels.index')->with('error', 'Gagal sinkronisasi label: ' . $e->getMessage());
        }
    }
}
