<?php

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Services\OtpService;
use App\Modules\Identity\Services\PhoneNumber;
use App\Modules\Identity\Services\Sms\SmsDeliveryFailed;
use App\Modules\Identity\Services\Sms\TermiiSmsGateway;
use Illuminate\Console\Command;

/**
 * Checks the Termii setup without sending anything (key, credit, sender ID),
 * and with --send sends one real test SMS. Run it on each server after
 * changing the SMS settings.
 */
class CheckSms extends Command
{
    protected $signature = 'whyme:sms-check {--send= : A Nigerian mobile number to send one real test SMS to}';

    protected $description = 'Check the Termii SMS settings, and optionally send a test SMS';

    public function handle(): int
    {
        /** @var array{base_url: string, api_key: ?string, sender_id: string, channel: string} $config */
        $config = config('whyme.sms.termii');
        $driver = (string) config('whyme.sms.driver');
        $termii = new TermiiSmsGateway($config);
        $ok = true;

        $this->line("SMS driver: <info>{$driver}</info>".($driver === 'termii' ? '' : '  (OTP codes are written to the log, not sent. Set SMS_DRIVER=termii to send.)'));
        if (OtpService::bypassCode() !== null) {
            $ok = false;
            $this->warn('OTP_BYPASS_CODE is ON: sign-up, new-device sign-in (and bank details while Paystack is on test keys) accept a fixed code instead of the SMS. Remove it before launch.');
        }
        $this->line("Termii base URL: {$config['base_url']}");
        $this->line("Sender ID: {$config['sender_id']}   Channel: {$config['channel']}");

        try {
            $balance = $termii->balance();
            $this->line(sprintf('API key: <info>valid</info> (account "%s", balance %s %.2f)', $balance['user'], $balance['currency'], $balance['balance']));
            if ($balance['balance'] <= 0) {
                $ok = false;
                $this->error('The Termii balance is empty: top up before going live.');
            }

            $ids = $termii->senderIds();
            $mine = collect($ids)->firstWhere('sender_id', $config['sender_id']);
            if ($mine === null) {
                $ok = false;
                $this->error("Sender ID \"{$config['sender_id']}\" is not on this Termii account. SMS will be refused until it is requested and approved.");
            } elseif (strtolower($mine['status']) !== 'active') {
                $ok = false;
                $this->error("Sender ID \"{$config['sender_id']}\" is {$mine['status']}: SMS will be refused until Termii approves it.");
            } else {
                $this->line("Sender ID \"{$config['sender_id']}\": <info>active</info>");
            }
            if ($ids !== [] && $mine === null) {
                $this->line('Sender IDs on the account: '.collect($ids)->map(fn ($i) => "{$i['sender_id']} ({$i['status']})")->join(', '));
            }
            if ($config['channel'] !== 'dnd') {
                $this->warn('Channel is not "dnd": OTPs will not reach numbers on Do-Not-Disturb.');
            }
        } catch (SmsDeliveryFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($to = $this->option('send')) {
            $phone = PhoneNumber::normalise((string) $to);
            if ($phone === null) {
                $this->error('That is not a valid Nigerian mobile number.');

                return self::FAILURE;
            }
            try {
                $id = $termii->sendAndReturnId($phone, 'WHY ME test message: SMS sending is working.');
                $this->info('Test SMS accepted by Termii for '.PhoneNumber::mask($phone).". Message ID: {$id}");
            } catch (SmsDeliveryFailed $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
