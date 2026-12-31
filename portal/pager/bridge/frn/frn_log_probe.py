#!/usr/bin/env python3

import argparse
import json
import re
from pathlib import Path

LINE = re.compile(
    r"^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d+): (.*)$"
)


def blocks(lines):
    block = None
    client_next = False

    for raw in lines:
        match = LINE.match(raw.rstrip("\r\n"))
        stamp, msg = match.groups() if match else ("", "")

        if block is not None and msg.startswith("-- "):
            if len(block[2]) < 513:
                block[2].append(msg[3:])
            continue

        if block is not None:
            yield block
            block = None

        if msg == "FRN active client list updated":
            client_next = True

        elif msg == "FRN list received:":
            block = (stamp, client_next, [])
            client_next = False

        else:
            client_next = False

    if block is not None:
        yield block


def probe(lines, marker):
    clients = {}

    for stamp, client_list, rows in blocks(lines):
        if client_list:
            clients = {}

            if len(rows) > 512:
                continue

            for row in rows:
                ident = re.search(r"<ID>([^<]+)</ID>", row)
                name = re.search(r"<ON>([^<]+)</ON>", row)

                if ident and name:
                    call = name.group(1).split(",", 1)[0].strip()

                    if re.fullmatch(r"[A-Za-z0-9_-]{1,32}", call):
                        clients[ident.group(1)] = call

        elif len(rows) == 3 and rows[1] == marker:
            yield {
                "received_at": stamp,
                "sender": clients.get(rows[0]),
                "message": marker,
                "observed_flag": rows[2]
            }


def self_test():
    sample = [
        "FRN active client list updated",
        "FRN list received:",
        "-- <ON>OB508A, Test</ON><ID>test-id</ID>",
        "FRN list received:",
        "-- test-id",
        "-- TEST-PAGER",
        "-- A",
        "FRN list received:",
        "-- test-id",
        "-- OTHER-MESSAGE",
        "-- P"
    ]

    lines = [
        "2026-12-31 00:00:00.000: " + s
        for s in sample
    ]

    result = list(probe(lines, "TEST-PAGER"))

    assert len(result) == 1
    assert result[0]["sender"] == "OB508A"
    assert result[0]["observed_flag"] == "A"
    assert not list(probe(lines, "MISSING"))

    print("PASS: FRN diagnostic parser")


if __name__ == "__main__":
    p = argparse.ArgumentParser()

    p.add_argument("--self-test", action="store_true")
    p.add_argument("--log", type=Path)
    p.add_argument("--marker")
    p.add_argument("--bridge")
    p.add_argument("--tg", type=int)

    args = p.parse_args()

    if args.self_test:
        self_test()
    else:
        if not all([args.log, args.marker, args.bridge, args.tg]):
            p.error("Missing diagnostic arguments")

        with args.log.open(errors="replace") as f:
            for event in probe(f, args.marker):
                event.update(
                    bridge=args.bridge,
                    tg=args.tg
                )
                print(json.dumps(event, ensure_ascii=False))
