<?php

// A stand-in for the hand of Zrzur Bot: it writes down what it is asked.

namespace ZrzurBot;

final class Hand
{
    /** @var list<array{string, string, string, array<string, mixed>, string|null}> */
    public static array $calls = [];

    /** What it answers. null: it breaks. */
    public static ?bool $says = true;

    public static function person(string $extension, mixed $user, string $kind, array $words, ?string $url = null, array $actions = []): bool
    {
        return self::note('person', $extension, $kind, $words, $url);
    }

    public static function event(string $extension, string $kind, mixed $server, array $facts, ?string $url = null): bool
    {
        return self::note('event', $extension, $kind, $facts, $url);
    }

    private static function note(string $what, string $extension, string $kind, array $words, ?string $url): bool
    {
        self::$calls[] = [$what, $extension, $kind, $words, $url];

        return self::$says ?? throw new \RuntimeException('stand-in, broken');
    }
}
