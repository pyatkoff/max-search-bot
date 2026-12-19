"""One private socket activation, one request, no retries. Never serve over HTTP."""
import os
import re
import socket
import subprocess
import sys
from pathlib import Path


def exchange(php, operation):
    limit = {"view": 8388608 + 64, "login": 2048 + 64, "logout": 128}[operation]
    writer = Path.cwd()
    state = writer.parent / "reader/state"
    if (writer.name != "writer" or not Path(php).is_absolute()
            or not state.is_dir() or state.resolve() != state):
        return 1
    os.umask(0o077)
    with socket.socket(fileno=0) as peer:
        if peer.family != socket.AF_UNIX or peer.type != socket.SOCK_STREAM:
            return 1
        peer.settimeout(3)
        frame = bytearray()
        while len(frame) <= limit:
            block = peer.recv(min(65536, limit + 1 - len(frame)))
            if not block:
                break
            frame.extend(block)
        if not frame or len(frame) > limit:
            return 1
        command = [php, "-d", "display_errors=0", "-d", "log_errors=0",
                   "-d", "allow_url_fopen=0", "-d", "auto_prepend_file=",
                   "-d", "auto_append_file=", "-d", "session.auto_start=0",
                   "-d", f"open_basedir={writer}:{state}", str(writer / "Receiver.php"), operation]
        result = subprocess.run(command, input=frame, env={}, close_fds=True,
                                stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=5)
        expected = rb"[0-9a-f]{128}\n" if operation == "login" else rb"ok\n"
        if result.returncode or not re.fullmatch(expected, result.stdout):
            return 1
        peer.sendall(result.stdout)
        peer.shutdown(socket.SHUT_WR)
    return 0


if __name__ == "__main__":
    try:
        sys.exit(exchange(*sys.argv[1:]))
    except Exception:
        # Never return a partial result or include the input in diagnostics.
        sys.exit(1)
