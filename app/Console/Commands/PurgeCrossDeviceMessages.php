<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeCrossDeviceMessages extends Command
{
    protected $signature = 'wa:purge-cross-device {--dry-run} {--days=}';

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
            $this->error('Tidak ada device JID valid di settings (gowa_paired_jid / gowa_device_id). Set dulu nomor yang terpasang.');
            return 1;
        }

        // Device values that carry digits are real JIDs (e.g. 628xx@s.whatsapp.net);
        // anything else is a placeholder and cannot be trusted as "ours".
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
            $this->line('Device yang dianggap milik CRM: ' . implode(', ', $keep));
            return 0;
        }

        $deleted = $query->delete();
        $this->info("Berhasil menghapus {$deleted} pesan lintas device.");

        return 0;
    }
}
