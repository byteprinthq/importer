<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

/** Looks at the other side before anything is brought. Nothing changes, here or there. */
final class LookController
{
    /** The servers a client key can see on another panel. */
    public function panel(Request $request, Server $server): JsonResponse
    {
        return new JsonResponse(['servers' => $this->asked($request, $server)->servers()]);
    }

    /** What the other panel says about one of them: where its files are, its variables, ports and databases. */
    public function panelServer(Request $request, Server $server): JsonResponse
    {
        $old = $this->asked($request, $server)->server($request->string('server')->toString());
        $same = $request->user()->can('startup.read', $server) ? count(OtherPanel::compare($server, $old['variables'])) : 0;
        unset($old['variables']);

        return new JsonResponse($old + ['variables' => $same]);
    }

    public function look(Request $request, Server $server): JsonResponse
    {
        Rules::need($request->user(), $server);
        Rules::untrimmed($request);
        $request->validate(['source' => ['required_without:place', 'array'], 'place' => ['nullable', 'integer'], 'folder' => ['nullable', 'string', 'max:2048'], 'confirm' => ['nullable', 'string', 'max:191'], 'changed' => ['boolean']]);
        $source = self::source($request, $server);
        [$program, $why] = Rules::program($server);
        if ($program === null) {
            if ($source->kind() !== 'archive') {
                return new JsonResponse(['message' => $why, 'code' => 'no_program'], 503);
            }
            $file = Outside::file($source->data['address']);

            return new JsonResponse(['format' => str_replace('importer-archive.', '', $file['name']), 'size' => $file['size'], 'label' => $source->label()]);
        }
        [, $seen] = $source->look($program, $request->user(), $request->string('folder')->toString(), $request->filled('confirm') ? $request->string('confirm')->toString() : null, $request->boolean('changed'));

        return new JsonResponse($seen + ['label' => $source->label()]);
    }

    /** From what was typed, or from a place this person keeps. */
    public static function source(Request $request, Server $server): Source
    {
        if ($request->filled('place')) {
            $place = Place::query()->whereKey($request->integer('place'))->where('user_id', $request->user()->id)->first() ?? throw new Refused('place_gone', status: 404);

            return self::allowed(new Source($place->source), $server);
        }

        return self::allowed(Source::from($request->array('source')), $server);
    }

    public static function allowed(Source $source, Server $server): Source
    {
        $kinds = Rules::kinds($server);
        // Somebody who came with a key types the same details afterwards as for SFTP. Where SFTP itself is not allowed, only a
        // user name as a panel gives it ("name.1a2b3c4d") goes through.
        $fromPanel = $source->kind() === 'sftp' && in_array('panel', $kinds, true) && preg_match('/\.[0-9a-f]{8}$/i', (string) ($source->data['user'] ?? '')) === 1;
        if (! in_array($source->kind(), $kinds, true) && ! $fromPanel) {
            throw new Refused('kind_off', status: 403);
        }

        return $source;
    }

    private function asked(Request $request, Server $server): OtherPanel
    {
        Rules::need($request->user(), $server);
        if (! in_array('panel', Rules::kinds($server), true)) {
            throw new Refused('kind_off', status: 403);
        }
        $request->validate(['address' => ['required', 'string', 'max:500'], 'key' => ['required', 'string', 'max:200']]);

        return new OtherPanel($request->string('address')->toString(), $request->string('key')->trim()->toString());
    }
}
