<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use App\Notifications\ContactReplyNotification;
use App\Services\ContactInboxService;
use App\Services\CustomerReplyNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class ContactMessageController extends Controller
{
    private const CUSTOMER_FIELDS = ['id', 'topic', 'message', 'images', 'created_at', 'reply', 'replied_at'];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:150'],
            'phone' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:255'],
            'topic' => ['required', 'in:FEEDBACK,FRANCHISE,OTHER'],
            'message' => ['required', 'string', 'max:5000'],
            'images' => ['nullable', 'array', 'max:3'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);
        $images = collect($request->file('images', []))
            ->map(fn ($file) => $file->store('contact', 'public'))
            ->filter()
            ->values()
            ->all();
        $customerId = auth('sanctum')->id();
        $contact = new ContactMessage(collect($data)->except('images')->all());
        $contact->images = $images ?: null;
        $contact->customer_id = $customerId;
        $contact->save();

        rescue(fn () => app(ContactInboxService::class)->forwarded($contact));

        return response()->json([
            'message' => 'Đã tiếp nhận lời nhắn của bạn.',
            'data' => $customerId === null
                ? ['tracking_path' => $contact->trackingPath()]
                : $contact->only(self::CUSTOMER_FIELDS),
        ], 201)->header('Cache-Control', 'private, no-store');
    }

    public function mine(Request $request): JsonResponse
    {
        $messages = ContactMessage::where('customer_id', $request->user()->id)
            ->latest('id')->paginate(10, self::CUSTOMER_FIELDS);

        return response()->json($messages)->header('Cache-Control', 'private, no-store');
    }

    public function myMessage(Request $request, int $id): JsonResponse
    {
        $contact = ContactMessage::where('customer_id', $request->user()->id)->findOrFail($id);

        return response()->json(['data' => $contact->only(self::CUSTOMER_FIELDS)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function tracking(Request $request, int $id): JsonResponse
    {
        $contact = ContactMessage::whereNull('customer_id')->find($id);
        abort_unless($contact && hash_equals($contact->trackingKey(), (string) $request->header('X-Contact-Key')), 404);

        return response()->json(['data' => $contact->only(['topic', 'created_at', 'reply', 'replied_at'])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', 'in:pending,replied']]);
        $contacts = ContactMessage::query()
            ->when(($data['status'] ?? null) === 'pending', fn ($query) => $query->whereNull('replied_at'))
            ->when(($data['status'] ?? null) === 'replied', fn ($query) => $query->whereNotNull('replied_at'))
            ->latest('id')->paginate(20, ['id', 'name', 'topic', 'created_at', 'replied_at']);

        return response()->json($contacts)->header('Cache-Control', 'private, no-store');
    }

    public function show(int $id): JsonResponse
    {
        return $this->detail(ContactMessage::findOrFail($id));
    }

    public function reply(Request $request, int $id, CustomerReplyNotificationService $notifications): JsonResponse
    {
        $data = $request->validate(['reply' => ['required', 'string', 'max:5000']]);

        [$contact, $created] = DB::transaction(function () use ($data, $id, $request, $notifications): array {
            $contact = ContactMessage::lockForUpdate()->findOrFail($id);
            if ($contact->replied_at !== null) {
                abort_unless($contact->reply === $data['reply'], 409, 'Liên hệ này đã được phản hồi. Vui lòng tải lại nội dung.');
                return [$contact, false];
            }

            $contact->forceFill([
                'reply' => $data['reply'],
                'replied_at' => now(),
                'replied_by' => $request->user()->id,
            ])->save();
            if ($contact->customer_id !== null) {
                $notifications->contactReplied($contact);
            }
            return [$contact, true];
        }, 3);

        $transport = config('mail.mailers.'.config('mail.default').'.transport');
        if ($created && $contact->customer_id === null && in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)) {
            rescue(function () use ($contact): void {
                Notification::route('mail', $contact->email)->notify(new ContactReplyNotification($contact));
                $contact->forceFill(['reply_emailed_at' => now()])->save();
            });
        }

        return $this->detail($contact);
    }

    private function detail(ContactMessage $contact): JsonResponse
    {
        return response()->json(['data' => [
            ...$contact->only(['id', 'name', 'email', 'phone', 'address', 'topic', 'message', 'images', 'created_at', 'reply', 'replied_at', 'reply_emailed_at']),
            'has_customer_account' => $contact->customer_id !== null,
        ]])->header('Cache-Control', 'private, no-store');
    }
}
