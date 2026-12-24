<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Pterodactyl\Models\Server;

/** Tells the person who started an import that it has ended: through Zrzur Bot if they want that, else by mail, in their language. */
final class Letter extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param array<string, string|int> $values */
    private function __construct(private readonly string $about, private readonly array $values, private readonly string $link)
    {
        $this->queue = 'low';
    }

    public static function about(Import $import, Server $server): void
    {
        $user = $import->user();
        // Whoever pressed Stop knows.
        if ($import->status === 'stopped') {
            return;
        }
        // Zrzur never hears where the files came from: the name of the server and the kind are all.
        $kind = match (true) {
            $import->status === 'failed' => 'move_failed',
            $import->status === 'partial', $import->trial => 'move_waits',
            default => 'move_done',
        };
        $page = url("/server/$server->uuidShort/importer");
        $import->trial || Zrzur::event($kind, $server, ['server' => $server->name], $page);
        // Short ones are over before anybody has left the page.
        if ($user === null || $import->created_at->diffInSeconds(now()) < 60 || Zrzur::person($user, $kind, ['server' => $server->name], $page) || ! Rules::get('mail')) {
            return;
        }
        $user->notify((new self($import->status, ['server' => $server->name, 'from' => $import->label, 'count' => $import->lacks()], $page))->locale($user->language ?? 'en'));
    }

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $say = fn (string $word): string => (string) trans("ext-importer::server.mail_$word", $this->values);
        // Lines of a mail understand signs like # and [ ]; the name of a server must not become a link.
        $plain = fn (string $line): string => (string) preg_replace('/([\\\\`*_{}\[\]()#+\-!|<>])/', '\\\\$1', $line);

        return (new MailMessage)->subject($say("{$this->about}_subject"))->greeting($say("{$this->about}_subject"))->line($plain($say($this->about)))->action($say('open'), $this->link);
    }
}
