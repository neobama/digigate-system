<?php

namespace App\Services;

use App\Filament\Resources\ExpenseResource;
use App\Models\Expense;
use App\Models\TelegramChat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class DonoTelegramService
{
    public function __construct(
        private TelegramService $telegram,
        private DonoOperations $operations,
        private DonoChatService $chat,
    ) {}

    public function isAdminChat(string $chatId): bool
    {
        if (in_array($chatId, $this->telegram->adminChatIds(), true)) {
            return true;
        }

        return TelegramChat::query()->where('chat_id', $chatId)->where('is_admin', true)->exists();
    }

    public function keyboard(): array
    {
        return [
            'keyboard' => [
                [['text' => 'Dono'], ['text' => 'Ringkasan']],
                [['text' => 'Tertunda'], ['text' => 'Catat pengeluaran']],
            ],
            'resize_keyboard' => true,
        ];
    }

    public function handleText(string $chatId, string $text): bool
    {
        if (! $this->isAdminChat($chatId)) {
            if (preg_match('/^\/dono\b/i', $text) || in_array(mb_strtolower($text), ['dono', 'ringkasan', 'tertunda', 'catat pengeluaran'], true)) {
                $this->telegram->sendMessage($chatId, 'Dono di Telegram hanya untuk admin.', [], false);

                return true;
            }

            return false;
        }

        $command = strtolower(preg_replace('/@[\w_]+$/', '', explode(' ', trim($text), 2)[0] ?? ''));
        $lower = mb_strtolower(trim($text), 'UTF-8');

        if (in_array($command, ['/dono', 'dono'], true) && trim(substr($text, strlen($command))) === '') {
            $this->telegram->sendMessage($chatId, "Dono siap.\n• Ringkasan\n• Tertunda\n• Cek stok, contoh: stok RAM\n• Progres invoice, contoh: progres INV-20260122-693\n• Catat pengeluaran, contoh: pengeluaran 150000 token listrik, lalu kirim foto buktinya\n• /batal untuk membatalkan pencatatan", $this->keyboard(), false);

            return true;
        }

        if ($command === '/batal' || $lower === 'batal') {
            Cache::forget($this->draftKey($chatId));
            $this->telegram->sendMessage($chatId, 'Pencatatan pengeluaran dibatalkan.', $this->keyboard(), false);

            return true;
        }

        if ($lower === 'ringkasan' || str_starts_with($lower, 'dono ringkasan')) {
            $this->telegram->sendMessage($chatId, e($this->operations->answer('ringkasan', 'admin', '', $this->adminUser())['reply'] ?? ''), $this->keyboard(), false);

            return true;
        }

        if ($lower === 'tertunda' || str_starts_with($lower, 'dono tertunda')) {
            $this->telegram->sendMessage($chatId, e($this->operations->answer('tertunda', 'admin', '', $this->adminUser())['reply'] ?? ''), $this->keyboard(), false);

            return true;
        }

        if ($lower === 'catat pengeluaran') {
            $this->telegram->sendMessage($chatId, 'Kirim nominal dan keterangan, contoh: pengeluaran 150000 token listrik. Setelah itu kirim foto buktinya.', $this->keyboard(), false);

            return true;
        }

        if ($this->looksLikeExpense($lower) || Cache::has($this->draftKey($chatId))) {
            $this->rememberExpense($chatId, $text);

            return true;
        }

        if (str_starts_with($command, '/') && $command !== '/dono') {
            return false;
        }

        $message = str_starts_with($lower, 'dono ') ? trim(mb_substr($text, 5)) : $text;
        $operational = $this->operations->answer($message, 'admin', '', $this->adminUser());
        if ($operational) {
            $this->telegram->sendMessage($chatId, e($operational['reply']), $this->keyboard(), false);

            return true;
        }

        if (str_starts_with($lower, 'dono')) {
            $result = $this->chat->parseIntent($message, [], 'admin', '');
            $reply = $result['reply'];
            if (! empty($result['action']['url'])) {
                $reply .= "\n".$result['action']['url'];
            }
            $this->telegram->sendMessage($chatId, e($reply), $this->keyboard(), false);

            return true;
        }

        return false;
    }

    public function handlePhoto(string $chatId, array $message): bool
    {
        if (! $this->isAdminChat($chatId)) {
            return false;
        }

        $draft = Cache::get($this->draftKey($chatId));
        $caption = trim((string) ($message['caption'] ?? ''));
        if (! is_array($draft) && $caption !== '' && $this->looksLikeExpense(mb_strtolower($caption, 'UTF-8'))) {
            $draft = $this->parseExpense($caption);
        }

        if (! is_array($draft)) {
            return false;
        }

        if (empty($draft['amount'])) {
            $this->telegram->sendMessage($chatId, 'Kirim dulu nominal pengeluarannya, contoh: pengeluaran 150000 token listrik. Setelah itu kirim foto bukti.', $this->keyboard(), false);

            return true;
        }

        $fileId = $this->photoFileId($message);
        if ($fileId === null) {
            $this->telegram->sendMessage($chatId, 'Bukti harus berupa foto.', [], false);

            return true;
        }

        $file = $this->telegram->downloadFile($fileId);
        if ($file === null) {
            $this->telegram->sendMessage($chatId, 'Foto bukti gagal diunduh. Kirim ulang fotonya.', [], false);

            return true;
        }

        $disk = config('filesystems.default') === 's3' ? 's3_public' : 'public';
        $path = 'expenses/telegram-'.Str::uuid().'.'.$file['extension'];
        Storage::disk($disk)->put($path, $file['contents']);

        $admin = $this->adminUser();
        if ($admin) {
            \Illuminate\Support\Facades\Auth::onceUsingId($admin->id);
        }

        $expense = Expense::query()->create([
            'description' => $draft['description'],
            'amount' => $draft['amount'],
            'expense_date' => $draft['expense_date'] ?? now()->toDateString(),
            'fund_source' => $draft['fund_source'] ?? 'kas_kecil',
            'proof_of_payment' => $path,
        ]);
        Cache::forget($this->draftKey($chatId));

        $url = ExpenseResource::getUrl('edit', ['record' => $expense], true, 'admin');
        $this->telegram->sendMessage(
            $chatId,
            'Pengeluaran tercatat oleh Dono sebagai admin.'."\n"
            .'• '.e($expense->description)."\n"
            .'• Rp '.number_format((float) $expense->amount, 0, ',', '.')."\n"
            .'• Bukti tersimpan'."\n"
            .$url,
            $this->keyboard(),
            false
        );

        return true;
    }

    private function rememberExpense(string $chatId, string $text): void
    {
        $parsed = $this->parseExpense($text);
        if ($parsed['amount'] === null) {
            $this->telegram->sendMessage($chatId, 'Nominal belum terbaca. Contoh: pengeluaran 150000 token listrik.', [], false);

            return;
        }

        Cache::put($this->draftKey($chatId), $parsed, now()->addMinutes(30));
        $this->telegram->sendMessage(
            $chatId,
            'Siap mencatat pengeluaran Rp '.number_format($parsed['amount'], 0, ',', '.').' untuk '.e($parsed['description']).".\nKirim foto bukti pembayarannya. Ketik /batal jika ingin membatalkan.",
            [],
            false
        );
    }

    /** @return array{amount: ?float, description: string, expense_date: string, fund_source: string} */
    public function parseExpense(string $text): array
    {
        $amount = null;
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(juta|jt|rb|ribu)?/iu', $text, $match)) {
            $number = (float) str_replace(',', '.', $match[1]);
            $unit = mb_strtolower($match[2] ?? '', 'UTF-8');
            $amount = match ($unit) {
                'juta', 'jt' => $number * 1000000,
                'rb', 'ribu' => $number * 1000,
                default => (float) preg_replace('/\D+/', '', $match[1]),
            };
        }

        $description = trim(preg_replace('/\b(dono|buat|catat|pengeluaran|expense|rp)\b/iu', ' ', $text) ?? '');
        $description = trim(preg_replace('/\d+(?:[.,]\d+)?\s*(juta|jt|rb|ribu)?/iu', ' ', $description) ?? '');
        $description = trim(preg_replace('/\s+/', ' ', $description) ?? '');

        return [
            'amount' => $amount && $amount > 0 ? $amount : null,
            'description' => $description !== '' ? $description : 'Pengeluaran via Telegram',
            'expense_date' => now()->toDateString(),
            'fund_source' => str_contains(mb_strtolower($text, 'UTF-8'), 'bank') ? 'bank_perusahaan' : 'kas_kecil',
        ];
    }

    private function looksLikeExpense(string $lower): bool
    {
        return str_contains($lower, 'pengeluaran') || str_contains($lower, 'expense');
    }

    private function photoFileId(array $message): ?string
    {
        if (! empty($message['photo']) && is_array($message['photo'])) {
            $photo = end($message['photo']);

            return is_array($photo) ? ($photo['file_id'] ?? null) : null;
        }

        $document = $message['document'] ?? null;
        if (is_array($document) && str_starts_with((string) ($document['mime_type'] ?? ''), 'image/')) {
            return $document['file_id'] ?? null;
        }

        return null;
    }

    private function draftKey(string $chatId): string
    {
        return 'dono-telegram-expense:'.$chatId;
    }

    private function adminUser(): ?\App\Models\User
    {
        return \App\Models\User::query()->whereDoesntHave('employee')->orderBy('name')->first();
    }
}
