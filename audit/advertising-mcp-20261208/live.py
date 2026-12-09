"""Check advertising MCP server installation metadata without opening credentials."""
import json
from pathlib import Path
import socket
import stat

START, END = "2026-12-01", "2026-12-07"
ETC = Path("/etc/anytour-advertising")
APP = Path("/opt/anytour-advertising")
SOCKET = Path("/run/anytour-advertising/mcp.sock")
PROJECTS = ("anytour", "appleservice39", "max20")


def inspect(path):
    try:
        info = path.lstat()
    except FileNotFoundError:
        return {"type": "missing"}
    except PermissionError:
        return {"type": "inaccessible"}
    kinds = {stat.S_IFDIR: "directory", stat.S_IFREG: "file", stat.S_IFSOCK: "socket"}
    return {"type": kinds.get(stat.S_IFMT(info.st_mode), "unexpected"), "mode": oct(info.st_mode & 0o7777)}


def read_socket():
    checks = [
        ("initialize", {"protocolVersion": "2025-11-25"}),
        ("tools/list", {}),
        ("tools/call", {"name": "set_bids", "arguments": {}}),
    ]
    try:
        with socket.socket(socket.AF_UNIX) as connection:
            connection.settimeout(4)
            connection.connect(str(SOCKET))
            with connection.makefile("rb") as stream:
                replies = []
                for number, (method, params) in enumerate(checks, 1):
                    payload = {"jsonrpc": "2.0", "id": number, "method": method, "params": params}
                    connection.sendall(json.dumps(payload).encode() + b"\n")
                    reply = json.loads(stream.readline(65537))
                    if reply.get("id") != number:
                        return {"status": "invalid_reply"}
                    replies.append(reply)
    except PermissionError:
        return {"status": "inaccessible"}
    except (OSError, ValueError):
        return {"status": "unavailable"}
    tools = replies[1].get("result", {}).get("tools", [])
    return {"status": "observed", "initialized": bool(replies[0].get("result")),
            "only_read_tool": [tool.get("name") for tool in tools] == ["read_advertising_report"],
            "write_tool_rejected": replies[2].get("error", {}).get("code") == -32602}


credentials = ETC / "credentials"
access = {"base": inspect(ETC), "credentials": inspect(credentials),
          "reader": inspect(APP / "reader.py"), "collector": inspect(APP / "collect.py"),
          "socket": inspect(SOCKET)}
for project in PROJECTS:
    access[project] = {source: inspect(credentials / project / (source + ".token"))
                       for source in ("direct", "metrika")}
if access["socket"]["type"] == "socket":
    access["mcp_protocol"] = read_socket()
print(json.dumps({"start": START, "end": END, "access": access}, allow_nan=False))
