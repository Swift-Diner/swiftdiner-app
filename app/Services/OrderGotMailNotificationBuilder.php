<?php

namespace App\Services;


use App\Enums\SwitchBox;
use App\Mail\OrderGotMail;
use App\Models\FrontendOrder;
use App\Models\NotificationAlert;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Dipokhalder\Settings\Facades\Settings;

class OrderGotMailNotificationBuilder
{
    public int $orderId;
    public ?FrontendOrder $order;

    public function __construct($orderId)
    {
        $this->orderId = $orderId;
        $this->order = FrontendOrder::find($orderId);
    }

    public function send()
    {
        if (!blank($this->order)) {
            $recipients = app(OrderAlertRecipients::class)->forOrder($this->order);
            $emailArray = $recipients->pluck('email')->filter()->unique()->values()->all();

            if (count($emailArray) > 0) {
                try {
                    $notificationAlert = NotificationAlert::where(['language' => 'admin_and_branch_manager_new_order_message'])->first();
                    if ($notificationAlert && $notificationAlert->mail == SwitchBox::ON) {
                        try {
                            $message = new OrderGotMail($this->order->order_serial_no, $notificationAlert->mail_message);
                            if ($this->order->restaurant_id) {
                                $mail = Settings::group('mail')->all();
                                if (filter_var($mail['mail_from_email'] ?? null, FILTER_VALIDATE_EMAIL)) {
                                    $message->replyTo($mail['mail_from_email'], $mail['mail_from_name'] ?? null);
                                }
                            }
                            Mail::to(array_shift($emailArray))->bcc($emailArray)->send($message);
                        } catch (Exception $e) {
                            Log::info($e->getMessage());
                        }
                    }
                } catch (Exception $e) {
                    Log::info($e->getMessage());
                }
            }

        }
    }
}
