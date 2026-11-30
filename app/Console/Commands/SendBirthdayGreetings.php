<?php

namespace App\Console\Commands;

use App\Http\Services\EmailService;
use App\Http\Services\WhatsAppService;
use App\Models\Karyawan;
use App\Notifications\BirthdayGreetingNotification;
use App\Services\HrisWhatsAppAgent;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendBirthdayGreetings extends Command
{
    protected $signature = 'birthdays:send-greetings {--date= : Tanggal acuan, default hari ini (Y-m-d)}';

    protected $description = 'Kirim ucapan ulang tahun via in-app, push notification, email, dan Nova AI (WhatsApp & Nova Chat).';

    public function handle(
        EmailService $emailService,
        WhatsAppService $whatsAppService,
        HrisWhatsAppAgent $novaAgent
    ): int {
        $today = $this->option('date')
            ? Carbon::parse((string) $this->option('date'))->startOfDay()
            : now()->startOfDay();

        $dateStr = $today->toDateString();
        $dateLabel = $today->locale('id')->translatedFormat('d F Y');

        $employees = Karyawan::query()
            ->with('user')
            ->whereMonth('tanggal_lahir', $today->month)
            ->whereDay('tanggal_lahir', $today->day)
            ->whereRaw("UPPER(TRIM(COALESCE(status_karyawan, ''))) = ?", ['AKTIF'])
            ->whereHas('user', fn ($query) => $query
                ->where(fn ($activeQuery) => $activeQuery
                    ->whereNull('is_active')
                    ->orWhere('is_active', true)))
            ->orderBy('nama_karyawan')
            ->get();

        $sentNotif = 0;
        $sentEmail = 0;
        $sentWa = 0;
        $skipped = 0;

        foreach ($employees as $employee) {
            $user = $employee->user;

            if (! $user || $this->greetingExists($user, $dateStr)) {
                $skipped++;

                continue;
            }

            $employeeName = trim((string) ($employee->nama_karyawan ?: $user->name));

            // 1. In-app + Android Push Notification
            $user->notify(new BirthdayGreetingNotification($employeeName, $dateStr));
            $sentNotif++;

            // 2. Email Ucapan Ulang Tahun
            $targetEmail = trim((string) ($employee->email ?: $user->email ?: ''));
            if ($targetEmail !== '' && filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                $html = view('emails.birthday-greeting', [
                    'employeeName' => $employeeName,
                    'dateLabel' => $dateLabel,
                ])->render();

                if ($emailService->send($targetEmail, "Selamat Ulang Tahun, {$employeeName}!", $html)) {
                    $sentEmail++;
                }
            }

            // 3. Ucapan oleh Nova Agent (WhatsApp + Nova Chat in-app)
            $novaMessage = $this->buildNovaBirthdayMessage($employeeName);
            $novaAgent->pushNovaProactiveMessage($user, $novaMessage, 24);

            $phone = trim((string) ($employee->no_hp ?: ''));
            if ($phone !== '') {
                if ($whatsAppService->sendMessage($phone, $novaMessage)) {
                    $sentWa++;
                }
            }
        }

        $this->info(
            "Ucapan ulang tahun {$dateStr}: {$sentNotif} push/in-app, {$sentEmail} email, {$sentWa} WA Nova dikirim, {$skipped} dilewati."
        );

        return self::SUCCESS;
    }

    private function buildNovaBirthdayMessage(string $employeeName): string
    {
        $firstName = explode(' ', trim($employeeName))[0] ?: $employeeName;

        return "Halo Kak *{$firstName}*! Saya *Nova* dari HomPim Play HRIS.\n\n"
            ."Selamat ulang tahun, *{$employeeName}*! "
            ."Semoga panjang umur, selalu diberikan kesehatan, kebahagiaan, dan kesuksesan di setiap langkah bersama tim.\n\n"
            ."Nikmati hari spesial Kakak hari ini ya! Salam hangat dari seluruh keluarga besar *HomPim Play (CV. 3 Detik)*.";
    }

    private function greetingExists(object $user, string $date): bool
    {
        return $user->notifications()
            ->where('type', BirthdayGreetingNotification::class)
            ->where('data->date', $date)
            ->exists();
    }
}
