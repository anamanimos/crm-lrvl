<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeCrossDeviceMessages extends Command
{
    protected $signature = 'wa:purge-cross-device {--dry-run} {--days=} {--use-logs}';

    protected $description = 'Hapus pesan masuk yang tersimpan dari device/sesi WA lain (lintas device)';

    public function handle()
    {
        $pairedJid = trim((string) \App\Models\Setting::get('gowa_paired_jid', ''));
        $defaultDeviceId = trim((string) \App\Models\Setting::get('gowa_device_id', 'crm-session'));

        $normalize = fn ($v) => strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $v));

        $keep = [];
        // Only values that look like a real device JID (contain digits) count.
        foreach ([$pairedJid, $defaultDeviceId] as $candidate) {
            if (!empty($candidate) && preg_match('/\d/', $candidate)) {
                $keep[] = $normalize($candidate);
            }
        }
        $keep = array_values(array_unique(array_filter($keep)));

        if (empty($keep)) {
            $detected = app(\App\Services\WaGateway::class)->resolveConnectedJid($defaultDeviceId);
            if ($detected) {
                \App\Models\Setting::set('gowa_paired_jid', $detected);
                $keep[] = $normalize($detected);
                $this->info("Auto-detect Device terkoneksi dari GOWA: {$detected}");
            }
        }

        if (empty($keep)) {
            $this->error('Tidak ada device JID valid di settings (gowa_paired_jid / gowa_device_id) dan gagal auto-detect dari GOWA API.');
            return 1;
        }

        $this->line('Device yang dianggap milik CRM: ' . implode(', ', $keep));

        if ($this->option('use-logs')) {
            return $this->purgeUsingWebhookLogs($keep);
        }

        return $this->purgeUsingDeviceColumn($keep);
    }

    /**
     * New messages (post-migration): device_id column is populated directly.
     */
    protected function purgeUsingDeviceColumn(array $keep): int
    {
        $query = DB::table('messages')
            ->where('direction', 'in')
            ->whereNotNull('device_id')
            ->where('device_id', 'REGEXP', '[0-9]')
            ->whereNotIn(DB::raw("LOWER(REGEXP_REPLACE(device_id, '[^a-zA-Z0-9]', '', 'g'))"), $keep);

        if ($this->option('days')) {
            $query->where('created_at', '>=', now()->subDays((int) $this->option('days')));
        }

        $count = $query->count();

        if ($this->option('dry-run')) {
            $this->info("Dry-run: {$count} pesan lintas device akan dihapus.");
            return 0;
        }

        $deleted = $query->delete();
        $this->info("Berhasil menghapus {$deleted} pesan lintas device.");

        return 0;
    }

    /**
     * Legacy messages (pre-migration): join to webhook_logs payload by wa_message_id
     * and delete those whose original webhook device_id was not ours.
     */
    protected function purgeUsingWebhookLogs(array $keep): int
    {
        $normalizedDeviceExpr = "LOWER(REGEXP_REPLACE(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(w.payload, '$.device_id')), ''), '[^a-zA-Z0-9]', ''))";

        $placeholders = implode(',', array_fill(0, count($keep), '?'));

        $query = DB::table('messages as m')
            ->join('webhook_logs as w', 'm.wa_message_id', '=', 'w.message_id')
            ->where('m.direction', 'in')
            ->whereNotNull(DB::raw("JSON_EXTRACT(w.payload, '$.device_id')"))
            ->whereRaw("$normalizedDeviceExpr NOT IN ($placeholders)", $keep);

        if ($this->option('days')) {
            $query->where('m.created_at', '>=', now()->subDays((int) $this->option('days')));
        }

        $count = $query->count();

        if ($this->option('dry-run')) {
            $this->info("Dry-run (via webhook_logs): {$count} pesan lintas device akan dihapus.");

            // Show device distribution for transparency
            $dist = DB::table('webhook_logs as w')
                ->join('messages as m', 'm.wa_message_id', '=', 'w.message_id')
                ->where('m.direction', 'in')
                ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(w.payload, '$.device_id')) as device, COUNT(DISTINCT m.id) as cnt")
                ->groupBy('device')
                ->orderByDesc('cnt')
                ->limit(15)
                ->get();

            $this->table(['device_id', 'pesan tersimpan'], $dist->map(fn ($r) => [$r->device ?? '(null)', $r->cnt])->toArray());

            return 0;
        }

        $ids = $query->pluck('m.id')->all();
        $deleted = DB::table('messages')->whereIn('id', $ids)->delete();
        $this->info("Berhasil menghapus {$deleted} pesan lintas device (via webhook_logs).");

        return 0;
    }
}
