<?php

namespace App\Services;

use App\Models\Notification;
use App\Traits\PaginationTrait;
use Illuminate\Support\Facades\Auth;

class NotificationService
{
    use PaginationTrait;

    private $notificationObj;

    public function __construct()
    {
        $this->notificationObj = new Notification;
    }

    public function collection()
    {
        $notifications = $this->notificationObj->getQB()
            ->where('user_id', Auth::id());

        return $this->paginationAttribute($notifications);
    }

    public function readAllNotification(array $inputs)
    {
        $notifications = $this->notificationObj
            ->where('user_id', Auth::id())
            ->whereNull('read_at')
            ->when(! empty($inputs['ids']), fn ($q) => $q->whereIn('id', $inputs['ids']));

        $notifications->update(['read_at' => now()]);

        $data['message'] = __('message.notification_read_success');

        return $data;
    }

    public function markAsUnread(array $inputs)
    {
        $notifications = $this->notificationObj
            ->where('user_id', Auth::id())
            ->whereNotNull('read_at')
            ->when(! empty($inputs['ids']), fn ($q) => $q->whereIn('id', $inputs['ids']));

        $notifications->update(['read_at' => null]);

        $data['message'] = __('message.notification_unread_success');

        return $data;
    }

    public function unreadCount(): array
    {
        $count = $this->notificationObj
            ->where('user_id', Auth::id())
            ->whereNull('read_at')
            ->count();

        $data['unread_count'] = $count;

        return $data;
    }
}
