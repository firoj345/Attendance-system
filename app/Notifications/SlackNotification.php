<?php

namespace App\Notifications;

use App\Models\User;
use App\Models\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\SlackMessage;

class SlackNotification extends Notification
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    protected $user;
    protected $attendance;
    protected $message;
    protected $label;
    protected $slack_notification_status;
    protected $notificationType;

    public function __construct($label, $attendance, $user, $message, $notificationType = null)
    {
        $this->user = $user;
        $this->attendance = $attendance;
        $this->message = $message;
        $this->label = $label;
        $this->notificationType = $notificationType;
        $SettingsData = Settings::first();
        $this->slack_notification_status = $SettingsData->slack_notification_status ?? 'No';
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->line('The introduction to the notification.')
            ->action('Notification Action', url('/'))
            ->line('Thank you for using our application!');
    }


    public function toSlack($notifiable)
    {
        if ($this->slack_notification_status == 'Yes') {
            $user = User::where("_id", $this->user['_id'])->with('profile')->first();
            $red_bell_image = HOST_URL . '/images/bell.png';
            $profile_image = $this->label != 'Auto Clocking out!' ? @$user->profile->photo : $red_bell_image;

            // Check the notification type
            if ($this->notificationType === 'work_anniversary') {

                return (new SlackMessage)
                    ->from($this->label)
                    ->image($profile_image)
                    ->content($this->message);
            } elseif ($this->notificationType === 'birthday') {

                return (new SlackMessage)
                    ->from($this->label)
                    ->image($profile_image)
                    ->content($this->message);
            } elseif ($this->notificationType === 'increments') {

                return (new SlackMessage)
                    ->from($this->label)
                    ->image($profile_image)
                    ->content($this->message);
            } elseif ($this->notificationType === 'Auto_Logout_Reminder') {

                return (new SlackMessage)
                    ->from($this->label)
                    ->image($profile_image)
                    ->content($this->message);
            }

            elseif ($this->notificationType === 'broadcast') {
                return (new SlackMessage)
                    ->from($this->label)      
                    ->image($profile_image)
                    ->content($this->message);
            } else {

                return (new SlackMessage)
                    ->from($this->label)
                    ->image($profile_image)
                    ->content($user->first_name . " " . $user->last_name . ", " . $this->message);
            }
        } else {
            return false;
        }
    }
    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            //
        ];
    }
}
