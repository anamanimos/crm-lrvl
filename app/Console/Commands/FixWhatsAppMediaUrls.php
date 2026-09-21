<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\Setting;

class FixWhatsAppMediaUrls extends Command
{
    protected $signature = 'wa:fix-media-urls 
                            {--from=wag.anam.ch : Domain lama yang ingin diganti} 
                            {--to= : Domain baru tujuan (default diambil dari gowa_api_url)} 
                            {--reset-failed : Reset status media gagal menjadi pending agar bisa disinkronkan ulang} 
                            {--dry-run : Simulasi tanpa menyimpan perubahan ke database}';

    protected $description = 'Perbaiki URL media WhatsApp lama (wag.anam.ch) menjadi domain gateway aktif';

    public function handle()
    {
        $from = trim($this->option('from'));
        $to = trim($this->option('to') ?: '');
        $resetFailed = $this->option('reset-failed');
        $isDryRun = $this->option('dry-run');

        if (empty($to)) {
            $currentApiUrl = Setting::get('gowa_api_url', 'https://wag.nams.my.id');
            $parsedHost = parse_url($currentApiUrl, PHP_URL_HOST);
            $to = $parsedHost ?: 'wag.nams.my.id';
        }

        $this->info("Domain asal : {$from}");
        $this->info("Domain baru : {$to}");
        if ($isDryRun) {
            $this->warn("[MODE DRY-RUN] Tidak ada perubahan yang disimpan ke database.");
        }

        // 1. Cek & update setting gowa_api_url jika masih domain lama
        $gowaApiUrl = Setting::get('gowa_api_url', '');
        if (str_contains($gowaApiUrl, $from)) {
            $newApiUrl = str_replace($from, $to, $gowaApiUrl);
            $this->line("Setting gowa_api_url terdeteksi menggunakan domain lama: {$gowaApiUrl} -> {$newApiUrl}");
            if (!$isDryRun) {
                Setting::set('gowa_api_url', $newApiUrl);
                $this->info("Berhasil memperbarui setting gowa_api_url.");
            }
        }

        // 2. Hitung jumlah record yang terpengaruh
        $countMediaUrl = DB::table('messages')->where('media_url', 'like', "%{$from}%")->count();
        $countContent = DB::table('messages')->where('content', 'like', "%{$from}%")->count();
        $countMediaMeta = DB::table('messages')->where('media_meta', 'like', "%{$from}%")->count();

        $this->table(
            ['Kolom', 'Jumlah Baris Ditemukan'],
            [
                ['messages.media_url', $countMediaUrl],
                ['messages.content', $countContent],
                ['messages.media_meta', $countMediaMeta],
            ]
        );

        if ($countMediaUrl === 0 && $countContent === 0 && $countMediaMeta === 0) {
            $this->info("Tidak ada data pesan yang menggunakan domain {$from}.");
            return 0;
        }

        if (!$isDryRun) {
            $this->info("Memperbarui data di tabel messages...");

            if ($countMediaUrl > 0) {
                DB::table('messages')
                    ->where('media_url', 'like', "%{$from}%")
                    ->update([
                        'media_url' => DB::raw("REPLACE(media_url, '{$from}', '{$to}')")
                    ]);
                $this->line("- Berhasil memperbarui {$countMediaUrl} baris pada media_url.");
            }

            if ($countContent > 0) {
                DB::table('messages')
                    ->where('content', 'like', "%{$from}%")
                    ->update([
                        'content' => DB::raw("REPLACE(content, '{$from}', '{$to}')")
                    ]);
                $this->line("- Berhasil memperbarui {$countContent} baris pada content.");
            }

            if ($countMediaMeta > 0) {
                DB::table('messages')
                    ->where('media_meta', 'like', "%{$from}%")
                    ->update([
                        'media_meta' => DB::raw("REPLACE(media_meta, '{$from}', '{$to}')")
                    ]);
                $this->line("- Berhasil memperbarui {$countMediaMeta} baris pada media_meta.");
            }

            if ($resetFailed) {
                $resetCount = DB::table('messages')
                    ->where('media_status', 'failed')
                    ->where(function ($q) use ($to) {
                        $q->where('media_url', 'like', "%{$to}%")
                            ->orWhere('media_last_error', 'like', '%wag.anam.ch%')
                            ->orWhere('media_last_error', 'like', '%remote%');
                    })
                    ->update([
                        'media_status' => 'pending',
                        'media_last_error' => null,
                        'media_attempts' => 0
                    ]);
                $this->info("Berhasil mereset {$resetCount} pesan berstatus failed menjadi pending.");
            }

            $this->info("Proses perbaikan URL media selesai!");
        }

        return 0;
    }
}
