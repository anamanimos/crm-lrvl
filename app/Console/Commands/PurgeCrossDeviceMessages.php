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

        if (empty($pairedJid)) {
            $this->error('gowa_paired_jid belum tersimpan. Pairing dulu atau set manual di settings.');
            return 1;
        }

        $normalize = fn ($v) => strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $v));
        $keep = array_values(array_unique(array_filter([$normalize($pairedJid), $normalize($defaultDeviceId)])));

        $query = DB::table('messages')
            ->where('direction', 'in')
            ->whereNotNull('device_id')
            ->where('device_id', '!=', '');

        $query->whereNotIn(DB::raw("LOWER(REGEXP_REPLACE(device_id, '[^a-zA-Z0-9]', '', 'g'))"), $keep);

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
}
