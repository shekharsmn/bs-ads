"""Small configuration helpers for the existing BS Ads private database proxy."""

import argparse
import ipaddress
import json
import re
from pathlib import Path


def network_settings(network):
    if network.get("Name") != "bs-ads-private" or network.get("Driver") != "bridge":
        raise ValueError("Expected the existing bs-ads-private bridge network")
    ranges = network.get("IPAM", {}).get("Config", [])
    addresses = [item for item in ranges if item.get("Gateway") == "172.23.0.1"]
    if len(addresses) != 1 or ipaddress.ip_network(addresses[0]["Subnet"]) != ipaddress.ip_network("172.23.0.0/16"):
        raise ValueError("BS Ads network addressing changed; configure the proxy explicitly")
    bridge = network.get("Options", {}).get("com.docker.network.bridge.name") or "br-" + network["Id"][:12]
    if not re.fullmatch(r"[a-zA-Z0-9_.-]{1,15}", bridge):
        raise ValueError("Invalid Docker bridge interface")
    return {"network_id": network["Id"], "bridge": bridge, "host": "172.23.0.1", "port": 3307}


def proxy_environment(source):
    # Preserve unrelated dotenv content, including multiline credentials.
    values = {"DB_HOST": "172.23.0.1", "DB_PORT": "3307", "DB_SOCKET": ""}
    lines = []
    found = set()
    for line in source.splitlines(keepends=True):
        match = re.match(r"\s*(?:export\s+)?(DB_HOST|DB_PORT|DB_SOCKET)\s*=", line)
        if match:
            key = match[1]
            if key not in found:
                lines.append(key + "=" + values[key] + "\n")
                found.add(key)
        else:
            lines.append(line)
    if lines and not lines[-1].endswith("\n"):
        lines[-1] += "\n"
    lines.extend(key + "=" + value + "\n" for key, value in values.items() if key not in found)
    return "".join(lines)


def remove_socket_mounts(config):
    for name, service in config["services"].items():
        if name != "php" and name != "scheduler" and not name.startswith("worker-"):
            continue
        service["volumes"] = [
            mount for mount in service.get("volumes", [])
            if mount.get("target") not in ("/run/mysqld", "/var/run/mysqld")
        ]
        # Explicit Compose environment entries override runtime.env.
        environment = service.get("environment") or {}
        for key, value in {"DB_HOST": "172.23.0.1", "DB_PORT": "3307", "DB_SOCKET": ""}.items():
            if key in environment:
                environment[key] = value
        if environment:
            service["environment"] = environment
    return config


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=["network", "environment", "compose"])
    parser.add_argument("source", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    if args.action == "environment":
        result = proxy_environment(args.source.read_text())
    else:
        data = json.loads(args.source.read_text())
        result = json.dumps(network_settings(data[0]) if args.action == "network" else remove_socket_mounts(data), indent=2) + "\n"
    args.output.write_text(result)


if __name__ == "__main__":
    main()
