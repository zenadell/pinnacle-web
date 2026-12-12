<?php

namespace App\Jobs;

use App\Models\User;
use App\Traits\Upload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class UserAllRecordDeleteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, Upload;

    public $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function handle(): void
    {
        $user = $this->user;
        $userId = $user->getKey();
        $userEmail = $user->email;
        $morphType = $user->getMorphClass();
        $filesToDelete = [];

        if (!empty($user->image)) {
            $filesToDelete[] = [
                'driver' => $user->image_driver ?: config('filesystems.default'),
                'file' => $user->image,
            ];
        }

        foreach (['deposits', 'funds', 'payouts'] as $table) {
            DB::table($table)
                ->where('user_id', $userId)
                ->pluck('information')
                ->each(function ($information) use (&$filesToDelete) {
                    $this->collectUploadedFiles($filesToDelete, $information);
                });
        }

        DB::table('user_kycs')
            ->where('user_id', $userId)
            ->pluck('kyc_info')
            ->each(function ($information) use (&$filesToDelete) {
                $this->collectUploadedFiles($filesToDelete, $information);
            });

        $ticketIds = DB::table('support_tickets')->where('user_id', $userId)->pluck('id');
        $messageIds = DB::table('support_ticket_messages')->whereIn('support_ticket_id', $ticketIds)->pluck('id');

        DB::table('support_ticket_attachments')
            ->whereIn('support_ticket_message_id', $messageIds)
            ->get(['driver', 'file'])
            ->each(function ($attachment) use (&$filesToDelete) {
                if (!empty($attachment->file)) {
                    $filesToDelete[] = [
                        'driver' => $attachment->driver ?: config('filesystems.default'),
                        'file' => $attachment->file,
                    ];
                }
            });

        DB::transaction(function () use ($userId, $userEmail, $morphType, $ticketIds, $messageIds) {
            DB::table('support_ticket_attachments')
                ->whereIn('support_ticket_message_id', $messageIds)
                ->delete();
            DB::table('support_ticket_messages')
                ->whereIn('support_ticket_id', $ticketIds)
                ->delete();
            DB::table('support_tickets')->where('user_id', $userId)->delete();

            DB::table('deposits')->where('user_id', $userId)->delete();
            DB::table('funds')->where('user_id', $userId)->delete();
            DB::table('payouts')->where('user_id', $userId)->delete();
            DB::table('transactions')->where('user_id', $userId)->delete();
            DB::table('user_kycs')->where('user_id', $userId)->delete();
            DB::table('user_logins')->where('user_id', $userId)->delete();
            DB::table('investments')->where('user_id', $userId)->delete();
            DB::table('money_transfers')
                ->where(function ($query) use ($userId) {
                    $query->where('sender_id', $userId)->orWhere('receiver_id', $userId);
                })
                ->delete();
            DB::table('referral_bonuses')
                ->where(function ($query) use ($userId) {
                    $query->where('from_user_id', $userId)->orWhere('to_user_id', $userId);
                })
                ->delete();
            DB::table('roles')->where('user_id', $userId)->delete();

            DB::table('in_app_notifications')
                ->where('in_app_notificationable_id', $userId)
                ->whereIn('in_app_notificationable_type', [$morphType, 'App\\User'])
                ->delete();
            DB::table('fire_base_tokens')
                ->where('tokenable_id', $userId)
                ->whereIn('tokenable_type', [$morphType, 'App\\User'])
                ->delete();
            DB::table('personal_access_tokens')
                ->where('tokenable_id', $userId)
                ->whereIn('tokenable_type', [$morphType, 'App\\User'])
                ->delete();
            DB::table('password_reset_tokens')->where('email', $userEmail)->delete();
            DB::table('password_resets')->where('email', $userEmail)->delete();

            // Keep referred users but remove their link to the deleted account.
            DB::table('users')->where('referral_id', $userId)->update(['referral_id' => null]);

            User::withTrashed()->whereKey($userId)->forceDelete();
        });

        Cache::forget('userRecord');
        Cache::forget('ticketRecord');
        Cache::forget('userKYCRecord');
        Cache::forget('payoutRecord');
        Cache::forget('paymentRecord');
        Cache::forget('user-is-online-' . $userId);

        foreach ($filesToDelete as $file) {
            try {
                $this->fileDelete($file['driver'], $file['file']);
            } catch (Throwable $exception) {
                Log::warning('Could not remove a file for a deleted user.', [
                    'user_id' => $userId,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }
    }

    private function collectUploadedFiles(array &$files, ?string $information): void
    {
        if (empty($information)) {
            return;
        }

        $fields = json_decode($information, true);
        if (!is_array($fields)) {
            return;
        }

        foreach ($fields as $field) {
            if (!is_array($field) || ($field['type'] ?? null) !== 'file' || empty($field['field_value'])) {
                continue;
            }

            $files[] = [
                'driver' => $field['field_driver'] ?? config('filesystems.default'),
                'file' => $field['field_value'],
            ];
        }
    }
}
