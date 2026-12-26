<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeCrossDeviceMessages extends Command
{
    protected $signature = 'wa:purge-cross-device {--dry-run} {--days=} {--use-logs}';

    protected $description = 'Hapus pesan masuk & keluar yang tersimpan dari device/sesi WA lain (lintas device)';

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
            ->whereNotNull('device_id')
            ->where('device_id', 'REGEXP', '[0-9]')
            ->whereNotIn(DB::raw("LOWER(REGEXP_REPLACE(device_id, '[^a-zA-Z0-9]', ''))"), $keep);

        if ($this->option('days')) {
            $query->where('created_at', '>=', now()->subDays((int) $this->option('days')));
        }

        $count = $query->count();

        if ($this->option('dry-run')) {
            $this->info("Dry-run: {$count} pesan lintas device (in & out) akan dihapus.");
            return 0;
        }

        $affectedCustomers = (clone $query)->whereNotNull('customer_id')->distinct()->pluck('customer_id')->all();
        $affectedGroups = (clone $query)->whereNotNull('wa_group_id')->distinct()->pluck('wa_group_id')->all();

        $deleted = $query->delete();
        $this->cleanupOrphanChatTimestamps($affectedCustomers, $affectedGroups);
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
            ->whereNotNull(DB::raw("JSON_EXTRACT(w.payload, '$.device_id')"))
            ->whereRaw("$normalizedDeviceExpr NOT IN ($placeholders)", $keep);

        if ($this->option('days')) {
            $query->where('m.created_at', '>=', now()->subDays((int) $this->option('days')));
        }

        $count = (clone $query)->distinct()->count('m.id');

        if ($this->option('dry-run')) {
            $this->info("Dry-run (via webhook_logs): {$count} pesan lintas device (in & out) akan dihapus.");

            // Show device distribution for transparency
            $dist = DB::table('webhook_logs as w')
                ->join('messages as m', 'm.wa_message_id', '=', 'w.message_id')
                ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(w.payload, '$.device_id')) as device, COUNT(DISTINCT m.id) as cnt")
                ->groupBy('device')
                ->orderByDesc('cnt')
                ->limit(15)
                ->get();

            $this->table(['device_id', 'pesan tersimpan'], $dist->map(fn ($r) => [$r->device ?? '(null)', $r->cnt])->toArray());

            return 0;
        }

        $ids = $query->distinct()->pluck('m.id')->all();
        if (empty($ids)) {
            $this->info('Berhasil menghapus 0 pesan lintas device (via webhook_logs).');
            return 0;
        }

        $affectedCustomers = DB::table('messages')->whereIn('id', $ids)->whereNotNull('customer_id')->distinct()->pluck('customer_id')->all();
        $affectedGroups = DB::table('messages')->whereIn('id', $ids)->whereNotNull('wa_group_id')->distinct()->pluck('wa_group_id')->all();

        $deleted = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $deleted += DB::table('messages')->whereIn('id', $chunk)->delete();
        }

        $this->cleanupOrphanChatTimestamps($affectedCustomers, $affectedGroups);
        $this->info("Berhasil menghapus {$deleted} pesan lintas device (via webhook_logs).");

        return 0;
    }

    /**
     * Clear last_chat_at on customers/groups that have no remaining messages after purge.
     */
    protected function cleanupOrphanChatTimestamps(array $customerIds, array $groupIds): void
    {
        if (!empty($customerIds)) {
            $emptyCustomers = DB::table('customers as c')
                ->whereIn('c.id', $customerIds)
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))->from('messages as m')->whereColumn('m.customer_id', 'c.id');
                })
                ->pluck('c.id')
                ->all();

            if (!empty($emptyCustomers)) {
                DB::table('customers')->whereIn('id', $emptyCustomers)->update(['last_chat_at' => null]);
            }
        }

        if (!empty($groupIds)) {
            $emptyGroups = DB::table('wa_groups as g')
                ->whereIn('g.id', $groupIds)
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))->from('messages as m')->whereColumn('m.wa_group_id', 'g.id');
                })
                ->pluck('g.id')
                ->all();

            if (!empty($emptyGroups)) {
                DB::table('wa_groups')->whereIn('id', $emptyGroups)->update(['last_chat_at' => null]);
            }
        }
    }
}
