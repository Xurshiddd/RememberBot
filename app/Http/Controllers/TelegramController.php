<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use App\Models\Task;

class TelegramController extends Controller
{
    private $botToken;

    public function __construct()
    {
        $this->botToken = env('TELEGRAM_BOT_TOKEN');
    }

    public function webhook(Request $request)
    {
        $data = $request->all();

        // Agar xabar mavjud bo‘lsa
        if (isset($data['message'])) {
            return $this->handleMessage($data['message']);
        }

        // Agar tugma bosilgan bo‘lsa
        if (isset($data['callback_query'])) {
            return $this->handleCallback($data['callback_query']);
        }

        return response()->json(['ok' => true]);
    }

    // T: bilan boshlangan xabarlarni qayta ishlash
    private function handleMessage($message)
    {
        $text = $message['text'] ?? null;
        $chatId = $message['chat']['id'];
        $messageId = $message['message_id'];

        // /apl komandasi
        if ($text === '/apl') {
            return $this->sendUndoneTasks($chatId);
        }

        // Agar T: bilan boshlansa → bazaga yozamiz
        if ($text && str_starts_with($text, "T:")) {

            $msg_id = $this->sendDoneButton($chatId, $messageId, "Topshiriq qabul qilindi");
            if ($msg_id) {
                Task::create([
                    'message_id' => $msg_id,
                    'chat_id' => $chatId,
                    'text' => $text,
                ]);
            }
            return;
        }
    }

    // Inline tugma bosilganda
    private function handleCallback($query)
    {
        $callbackId = $query['id'];
        $data = $query['data'];
        $chatId = $query['message']['chat']['id'];
        $messageId = $query['message']['message_id'];

        if (str_starts_with($data, "done:")) {
            $taskMessageId = explode(":", $data)[1];

            Task::where('message_id', $taskMessageId)->update([
                'status' => true,
                'inline_message_id' => null
            ]);

            // Xabarni o‘zgartirish
            $text = $query['message']['text'];
            $newText = $text . "\n\n✔️ TRUE";

            $this->editMessage($chatId, $messageId, $newText);

            $this->answerCallback($callbackId, "Bajarildi!");

            return;
        }
    }

    // Oxirgi 10 ta bajarilmagan topshiriq
    private function sendUndoneTasks($chatId)
    {
        // 1️⃣ Avvalgi /apl orqali yuborilgan xabarlarni o‘chiramiz
        $oldMessages = Task::whereNotNull('inline_message_id')->get();

        foreach ($oldMessages as $t) {
            // telegramdan o‘chirish
            $this->deleteMessage($chatId, $t->inline_message_id);

            // DBdan o‘chirilgan deb belgilash
            $t->inline_message_id = null;
            $t->save();
        }

        // 2️⃣ Status=false bo‘lgan eng oxirgi 10 ta taskni olish
        $tasks = Task::where('status', false)
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        if ($tasks->isEmpty()) {
            $this->sendMessage($chatId, "🎉 Bajarilmagan topshiriqlar yo‘q");
            return;
        }

        // 3️⃣ Har bir taskni yangi inline tugma bilan yuborish
        foreach ($tasks as $task) {

            $response = Http::post("https://api.telegram.org/bot{$this->botToken}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $task->text,
                'reply_markup' => json_encode([
                    'inline_keyboard' => [
                        [
                            ['text' => '✅ Bajarildi', 'callback_data' => "done:$task->message_id"]
                        ]
                    ]
                ])
            ])->json();

            // 4️⃣ Yuborilgan xabar ID sini table ga yozib qo'yamiz
            if (isset($response['result']['message_id'])) {
                $task->inline_message_id = $response['result']['message_id'];
                $task->save();
            }
            $this->deleteMessage($chatId, $task->message_id);
        }
    }

    private function deleteMessage($chatId, $messageId)
    {
        Http::post("https://api.telegram.org/bot{$this->botToken}/deleteMessage", [
            'chat_id' => $chatId,
            'message_id' => $messageId
        ]);
    }

    // Inline tugma yuborish
    private function sendDoneButton($chatId, $replyToMsgId, $text, $taskMessageId = null)
    {
        $id = $taskMessageId ?? $replyToMsgId;

        $button = [
            'inline_keyboard' => [
                [
                    ['text' => '✅ Bajarildi', 'callback_data' => "done:$id"]
                ]
            ]
        ];

        $url = "https://api.telegram.org/bot{$this->botToken}/sendMessage";

        // 📌 Telegram javobini olamiz
        $response = Http::post($url, [
            'chat_id' => $chatId,
            'text' => $text,
            'reply_to_message_id' => $replyToMsgId,
            'reply_markup' => json_encode($button)
        ])->json();

        // 📌 Agar xabar muvaffaqiyatli yuborilgan bo‘lsa → ID ni qaytaramiz
        if (isset($response['result']['message_id'])) {
            return $response['result']['message_id'];
        }

        return null;
    }


    private function editMessage($chatId, $messageId, $newText)
    {
        $url = "https://api.telegram.org/bot{$this->botToken}/editMessageText";

        Http::post($url, [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $newText
        ]);
    }

    private function sendMessage($chatId, $text)
    {
        Http::post("https://api.telegram.org/bot{$this->botToken}/sendMessage", [
            'chat_id' => $chatId,
            'text' => $text
        ]);
    }

    private function answerCallback($callbackId, $text)
    {
        Http::post("https://api.telegram.org/bot{$this->botToken}/answerCallbackQuery", [
            "callback_query_id" => $callbackId,
            "text" => $text,
            "show_alert" => false
        ]);
    }
}
