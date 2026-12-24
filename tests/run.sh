#!/usr/bin/env bash
# run.sh <panel>: every test of Importer on a test panel (byteprint-live1, byteprint-all ...), one line for each part.
#   ends with 0: everything right   1: something wrong or without a result   3: nothing wrong, but a part could not be tried (its line says why)
# It starts two far hosts in the network of the panel, and makes people, an egg and a server of its own. All of that goes again, nothing else does.
# While it runs the settings of Importer are its own; they are put back. Never point it at a panel people use.
# ONLY="units plans" tries only these. NODE_BOX=<container>: the program of Node, if it is not byteprint-node-<name of the panel>.
set -u; cd "$(dirname "$0")/.." || exit 1; export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
panel=${1:?which panel}; box=$panel-panel-1; net=${panel}_default; short=${panel#byteprint-}; node=${NODE_BOX:-byteprint-node-$short}
d=/tmp/impo-run; image=byteprint-importer-tests-$short:1; hosts="importer-tests-$short-far importer-tests-$short-plain"
wrong=0; skipped=0; mine=; far=
docker exec "$box" true || { echo "nothing was tried: $box does not answer"; exit 1; }

# Stops what runs inside, waits until it has taken its things away, then takes away the rest.
away() {
    trap - EXIT; trap '' INT TERM HUP  # timeout sends a second signal
    [ -n "$mine" ] && docker exec "$box" sh -c "for f in $d/*.pid; do [ -f \$f ] && kill \$(cat \$f) 2>/dev/null; done; n=0; while [ \$n -lt 90 ] && pgrep -f '[p]hp $d/' >/dev/null; do sleep 1; n=\$((n + 1)); done; rm -rf $d"
    [ -n "$far" ] && { docker rm -f $hosts; docker rmi "$image"; } >/dev/null 2>&1
}
trap away EXIT; trap 'echo "stopped from outside, not finished"; exit 143' INT TERM HUP

docker exec "$box" mkdir "$d" 2>/dev/null || { echo "nothing was tried: $box has $d already, another run is on or was killed"; exit 1; }
mine=1
tar -cf - extension.json plans.json php database resources/lang tests | docker exec -i "$box" tar -C "$d" -xf - || { echo 'nothing was tried: the files did not arrive'; exit 1; }
[ -n "$(docker exec "$box" sh -c "diff -rq $d/php /app/extensions/importer/php 2>&1")" ] && { echo 'WRONG the Importer installed there is not this one'; wrong=1; }

address=$(docker network inspect "$net" --format '{{range .IPAM.Config}}{{.Gateway}} {{end}}' | cut -d' ' -f1)
networks=$(docker exec "$node" sed -n 's/^private_networks *= *//p' /etc/byteprint-node/config.toml 2>/dev/null) || networks=none
reasons=$(docker exec "$box" timeout 60 php "$d/tests/run.ready.php" "$address" "${networks:-[]}") || { echo "nothing was tried: the panel does not start: $reasons" | head -5; exit 1; }
all=$(sed -n 's/^all|//p' <<< "$reasons"); [ -n "$all" ] && { echo "nothing was tried: $all"; exit 1; }

# part <name> <seconds> <file and arguments>: the limit counts inside the container.
part() {
    local name=$1 most=$2 why code=0 said out; shift 2
    [ -n "${ONLY:-}" ] && case " $ONLY " in *" ${name%% *} "*) ;; *) return ;; esac
    why=$(sed -n "s/^$name|//p" <<< "$reasons" | head -1)
    if [ -n "$why" ]; then echo "$name: skipped, $why"; skipped=1; return; fi
    if [[ $name = panel || $name = big ]] && [ -z "$far" ]; then hosts_up || { echo "$name: WRONG, the far hosts did not start"; wrong=1; return; }; fi
    docker exec -e FAR=importer-far -e PLAIN=importer-plain -e WORD="${word:-}" "$box" sh -c "echo \$\$ > $d/part.pid; exec timeout $most php $d/tests/$* > $d/out 2>&1" &
    wait $! || code=$?
    out=$(docker exec "$box" sh -c "cat $d/out; rm -f $d/out $d/part.pid" | cut -c1-600)
    said=$(grep -E '^(All [1-9][0-9]* fine\.|[0-9]+ of [0-9]+ wrong\.|[1-9][0-9]* asked, [0-9]+ wrong)$' <<< "$out" | tail -1)
    case $said in
        All*) said="$(cut -d' ' -f2 <<< "$said") right" ;;
        *' asked, 0 wrong') said="${said%% *} right" ;;
        *) [ $code -eq 0 ] && code=1; said="WRONG, ${said:-no result} (code $code$([ $code -eq 124 ] && echo ", longer than $most s"))" ;;
    esac
    [ $code -ne 0 ] && { wrong=1; case $said in WRONG*) ;; *) said="WRONG, $said but it ended with code $code" ;; esac; }
    # What was measured (lines that begin with two spaces) is shown in any case.
    echo "$name: $said"; [ $code -eq 0 ] && { grep -E '^  [^ ]' <<< "$out" | cut -c1-200 | sed 's/^/  /' || true; }
    [ $code -ne 0 ] && tail -40 <<< "$out" | sed 's/^/    /'
}

hosts_up() {
    local n i; far=1; word=$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')
    docker build -q -t "$image" -f tests/far.Dockerfile tests >/dev/null || return 1
    docker rm -f $hosts >/dev/null 2>&1
    for n in far plain; do
        docker create --name "importer-tests-$short-$n" --memory 256m --network "$net" --network-alias "importer-$n" --network-alias "$n.oldhost.example" -e WORD="$word" -e MODE=$n "$image" sh /start.sh >/dev/null &&
            docker cp tests/far.start.sh "importer-tests-$short-$n:/start.sh" >/dev/null 2>&1 && docker start "importer-tests-$short-$n" >/dev/null || return 1
    done
    for n in far plain; do
        for i in $(seq 60); do docker exec "$box" php -r "exit(@fsockopen('importer-$n', 22, \$a, \$b, 2) && @fsockopen('importer-$n', 21, \$a, \$b, 2) ? 0 : 1);" && continue 2; sleep 1; done
        return 1
    done
}

part units 120 units.php
part plans 180 plans.php
part 'zrzur stand' 120 zrzur.php stand
# The pretended Zrzur is that of the bot's own tests.
if ! grep -q '^zrzur real|' <<< "$reasons" && [[ -z ${ONLY:-} || " $ONLY " == *' zrzur '* ]]; then
    if [ ! -f ../zrzurbot/tests/zrzur.php ]; then reasons+=$'\nzrzur real|the tests of Zrzur Bot are not beside this folder'
    elif docker exec "$box" php -r "exit(@fsockopen('127.0.0.1', 9177) ? 0 : 1);"; then reasons+=$'\nzrzur real|other tests use the bot of this panel right now (127.0.0.1:9177)'
    else
        tar -C ../zrzurbot/tests -cf - zrzur.php check.php | docker exec -i "$box" sh -c "mkdir $d/tests/api && tar -C $d/tests/api -xf - && sed -i 's#/tmp/zbot-zrzur.json#$d/zrzur.json#' $d/tests/api/*.php"
        docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$box" sh -c "echo \$\$ > $d/api.pid; exec timeout 200 php -S 127.0.0.1:9177 $d/tests/api/zrzur.php >$d/api.log 2>&1"; sleep 2; api=1
    fi
fi
part 'zrzur real' 150 zrzur.php real
[ -n "${api:-}" ] && docker exec "$box" sh -c "kill \$(cat $d/api.pid); rm -f $d/api.pid" 2>/dev/null
part big 900 big.php
part panel 900 panel.php

[ $wrong -ne 0 ] && exit 1
[ $skipped -ne 0 ] && { echo 'nothing wrong, but not everything was tried'; exit 3; }
[ -n "${ONLY:-}" ] && echo "right, but only this was asked for: $ONLY" || echo 'everything was tried and is right'
