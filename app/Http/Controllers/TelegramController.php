<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use App\Models\Task;
use Illuminate\Support\Facades\Log;

class TelegramController extends Controller
{
    private string $botToken;

    public function __construct()
    {
        $this->botToken = env('TELEGRAM_BOT_TOKEN');
    }

    public function webhook(Request $request)
    {
        $data = $request->all();

        if (isset($data['message'])) {
            $this->handleMessage($data['message']);
        }

        if (isset($data['callback_query'])) {
            $this->handleCallback($data['callback_query']);
        }

        return response()->json(['ok' => true]);
    }

    /* ===================== MESSAGE ===================== */

    private function handleMessage(array $message): void
    {
        $text = $message['text'] ?? null;
        $chatId = $message['chat']['id'];
        $messageId = $message['message_id'];

        // /apl komandasi
        if ($text === '/apl') {
            $this->sendUndoneTasks($chatId);
            return;
        }

        // T: bilan boshlansa → task
        if ($text && str_starts_with($text, 'T:')) {

            $inlineMsgId = $this->sendDoneButton(
                $chatId,
                $messageId,
                '📌 Topshiriq qabul qilindi'
            );

            Task::create([
                'message_id' => $messageId,
                'chat_id' => $chatId,
                'text' => $text,
                'status' => false,
                'inline_message_id' => $inlineMsgId, // 👈 MANA SHU MUHIM
            ]);

        }
    }

    /* ===================== CALLBACK ===================== */

    private function handleCallback(array $query): void
    {
        $callbackId = $query['id'];
        $data = $query['data'];
        $chatId = $query['message']['chat']['id'];
        $messageId = $query['message']['message_id'];

        if (!str_starts_with($data, 'done:')) {
            return;
        }

        $taskMessageId = explode(':', $data)[1];

        // Taskni topamiz
        $task = Task::where('message_id', $taskMessageId)->first();

        if (!$task) {
            $this->answerCallback($callbackId, '❌ Task topilmadi');
            return;
        }

        // Statusni yangilaymiz
        $task->update([
            'status' => true,
        ]);

        // Matnni yangilaymiz va tugmani olib tashlaymiz
        Http::post("https://api.telegram.org/bot{$this->botToken}/editMessageText", [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $query['message']['text'] . "\n\n✅ BAJARILDI",
            'reply_markup' => json_encode(['inline_keyboard' => []]),
        ]);

        $this->answerCallback($callbackId, '✔️ Bajarildi');
    }

    /* ===================== /apl ===================== */

    private function sendUndoneTasks(int $chatId): void
    {
        // Avval eski inline message'larni o‘chiramiz
        Task::where('status', false)
            ->whereNotNull('inline_message_id')
            ->each(function ($task) use ($chatId) {
                $this->deleteMessage($chatId, $task->inline_message_id);
                $task->update(['inline_message_id' => null]);
            });


        // Oxirgi 10 ta bajarilmagan task
        $tasks = Task::where('status', false)
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        if ($tasks->isEmpty()) {
            $this->sendMessage($chatId, '🎉 Bajarilmagan topshiriqlar yo‘q');
            return;
        }

        foreach ($tasks as $task) {

            $response = Http::post("https://api.telegram.org/bot{$this->botToken}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $task->text,
                'reply_markup' => json_encode([
                    'inline_keyboard' => [
                        [
                            ['text' => '✅ Bajarildi', 'callback_data' => "done:{$task->message_id}"]
                        ]
                    ]
                ])
            ])->json();

            if (isset($response['result']['message_id'])) {
                $task->update([
                    'inline_message_id' => $response['result']['message_id']
                ]);
            }
        }
    }

    /* ===================== HELPERS ===================== */

    private function sendDoneButton(int $chatId, int $replyTo, string $text): ?int
    {
        $response = Http::post("https://api.telegram.org/bot{$this->botToken}/sendMessage", [
            'chat_id' => $chatId,
            'text' => $text,
            'reply_to_message_id' => $replyTo,
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => '✅ Bajarildi', 'callback_data' => "done:$replyTo"]
                    ]
                ]
            ])
        ])->json();

        return $response['result']['message_id'] ?? null;
    }


    private function deleteMessage(int $chatId, ?int $messageId): void
    {
        if (!$messageId)
            return;

        Http::post("https://api.telegram.org/bot{$this->botToken}/deleteMessage", [
            'chat_id' => $chatId,
            'message_id' => $messageId
        ]);
    }

    private function sendMessage(int $chatId, string $text): void
    {
        Http::post("https://api.telegram.org/bot{$this->botToken}/sendMessage", [
            'chat_id' => $chatId,
            'text' => $text
        ]);
    }

    private function answerCallback(string $callbackId, string $text): void
    {
        Http::post("https://api.telegram.org/bot{$this->botToken}/answerCallbackQuery", [
            'callback_query_id' => $callbackId,
            'text' => $text,
            'show_alert' => false
        ]);
    }
}
