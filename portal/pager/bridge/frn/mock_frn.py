import socket
import time
from pathlib import Path

with socket.socket() as server:
    server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    server.bind(("127.0.0.1", 31024))
    server.listen(1)
    server.settimeout(20)

    Path(__file__).with_name("ready").touch()
    print("MOCK FRN READY", flush=True)

    conn, addr = server.accept()

    with conn:
        conn.settimeout(10)

        stream = conn.makefile("rb")

        login = stream.readline(4096)
        assert login.startswith(b"CT:")

        conn.sendall(b"2014003\r\n<AL>OK</AL>\r\n")

        while True:
            command = stream.readline(4096)
            if not command:
                raise RuntimeError("Connection closed")
            if command.strip() == b"RX0":
                break

        conn.sendall(
            b"\x04" b"3\r\nLAB-ID\r\nLAB-TEXT-1\r\nA\r\n"
            b"\x05" b"3\r\nLAB-ID\r\nLAB-LIST-1\r\nA\r\n"
            b"\x04" b"3\r\nLAB-ID\r\nLAB-TEXT-2\r\nZ\r\n"
            b"\x04" b"2\r\nLAB-ID\r\nLAB-BAD-SHAPE\r\n"
        )

        print("TEST FRAMES SENT", flush=True)
        time.sleep(2)
