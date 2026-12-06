"""Loopback-only real TLS qualification of the production Symfony transport factory."""
import base64
import pathlib
import socket
import ssl
import subprocess
import tempfile
import threading
import time

ROOT = pathlib.Path(__file__).resolve().parents[4]
CLIENT = pathlib.Path(__file__).with_name("client.php")
HOST = "smtp.example.com"


def openssl(*args):
    subprocess.run(["openssl", *map(str, args)], check=True, capture_output=True, timeout=15)


def certificates(directory):
    ca = directory / "ca.pem"
    ca_key = directory / "ca.key"
    key = directory / "server.key"
    csr = directory / "server.csr"
    cert = directory / "server.pem"
    extensions = directory / "server.ext"
    extensions.write_text(
        "basicConstraints=critical,CA:FALSE\n"
        "keyUsage=critical,digitalSignature,keyEncipherment\n"
        "extendedKeyUsage=serverAuth\n"
        "subjectAltName=DNS:" + HOST + "\n"
    )
    openssl("req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
            "-subj", "/CN=Ephemeral SMTP test CA", "-addext", "basicConstraints=critical,CA:TRUE",
            "-addext", "keyUsage=critical,keyCertSign,cRLSign", "-keyout", ca_key, "-out", ca)
    openssl("req", "-new", "-newkey", "rsa:2048", "-nodes", "-subj", "/CN=" + HOST,
            "-keyout", key, "-out", csr)
    openssl("x509", "-req", "-in", csr, "-CA", ca, "-CAkey", ca_key, "-CAcreateserial",
            "-days", "1", "-sha256", "-extfile", extensions, "-out", cert)
    return ca, cert, key


def qualify(ca, cert, key, mode, scenario):
    commands = []
    sni = []
    failures = []
    encrypted = []
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.bind(("127.0.0.1", 0))
    listener.listen(1)
    listener.settimeout(8)
    port = listener.getsockname()[1]
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.minimum_version = ssl.TLSVersion.TLSv1_2
    ctx.load_cert_chain(cert, key)
    ctx.set_servername_callback(lambda sock, name, context: sni.append(name))

    def server():
        conn = None
        reader = None
        tls = False
        authenticated = False
        try:
            conn, _ = listener.accept()
            conn.settimeout(5)
            if mode == "implicit":
                conn = ctx.wrap_socket(conn, server_side=True)
                tls = True
                encrypted.append(conn.version())
            reader = conn.makefile("rb")
            if scenario == "silent-greeting":
                # TLS has completed, but the peer never sends its SMTP greeting.
                # Preserve the production socket timeout; wait for client cleanup.
                conn.settimeout(14)
                line = reader.readline(8192)
                if line:
                    assert line == b"QUIT\r\n", "Command before SMTP greeting"
                    commands.append(("QUIT", tls))
                    conn.sendall(b"221 bye\r\n")
                return
            conn.sendall(b"220 fixture ESMTP\r\n")
            while True:
                line = reader.readline(8192)
                if not line:
                    break
                command = line.split(b" ", 1)[0].strip().upper()
                commands.append((command.decode("ascii"), tls))
                if command == b"EHLO":
                    if not tls:
                        if scenario == "no-starttls":
                            conn.sendall(b"250-fixture\r\n250 AUTH PLAIN\r\n")
                        else:
                            conn.sendall(b"250-fixture\r\n250-STARTTLS\r\n250 AUTH PLAIN\r\n")
                    elif scenario == "no-auth":
                        conn.sendall(b"250 fixture\r\n")
                    else:
                        conn.sendall(b"250-fixture\r\n250 AUTH PLAIN\r\n")
                elif command == b"STARTTLS":
                    assert not tls and mode == "starttls"
                    conn.sendall(b"220 ready\r\n")
                    reader.close()
                    reader = None
                    conn = ctx.wrap_socket(conn, server_side=True)
                    tls = True
                    encrypted.append(conn.version())
                    reader = conn.makefile("rb")
                elif command == b"AUTH":
                    assert tls, "Credentials sent before TLS"
                    parts = line.strip().split()
                    assert len(parts) == 3 and parts[1] == b"PLAIN"
                    value = base64.b64decode(parts[2], validate=True)
                    assert value == b"fixture-login\x00fixture-login\x00fixture-password"
                    if scenario == "bad-auth":
                        conn.sendall(b"535 authentication rejected\r\n")
                    else:
                        authenticated = True
                        conn.sendall(b"235 authenticated\r\n")
                elif command in (b"MAIL", b"RCPT"):
                    assert tls and authenticated, "Envelope before TLS authentication"
                    conn.sendall(b"250 accepted\r\n")
                elif command == b"DATA":
                    assert tls and authenticated, "Message before TLS authentication"
                    conn.sendall(b"354 end with dot\r\n")
                    while True:
                        body = reader.readline(8192)
                        if not body:
                            raise AssertionError("Incomplete SMTP message")
                        if body == b".\r\n":
                            break
                    conn.sendall(b"250 accepted\r\n")
                elif command == b"RSET":
                    conn.sendall(b"250 reset\r\n")
                elif command == b"QUIT":
                    conn.sendall(b"221 bye\r\n")
                    break
                else:
                    raise AssertionError("Unexpected SMTP command")
        except (ssl.SSLError, ConnectionResetError, BrokenPipeError) as error:
            if scenario not in ("wrong-name", "untrusted"):
                failures.append(type(error).__name__)
        except Exception as error:
            failures.append(type(error).__name__ + ": " + str(error))
        finally:
            if reader is not None:
                reader.close()
            if conn is not None:
                conn.close()

    thread = threading.Thread(target=server, daemon=True)
    thread.start()
    try:
        name = "wrong.example.com" if scenario == "wrong-name" else HOST
        trust = "-" if scenario == "untrusted" else str(ca)
        started = time.monotonic()
        client = subprocess.run(
            ["php", str(CLIENT), mode, str(port), name, trust],
            cwd=ROOT, capture_output=True, text=True, timeout=20,
        )
        elapsed = time.monotonic() - started
        thread.join(8)
        assert not thread.is_alive(), "SMTP fixture did not terminate"
        assert not failures, failures
        assert client.returncode == (0 if scenario == "valid" else 10), (
            mode, scenario, client.returncode, client.stderr
        )
        if scenario == "silent-greeting":
            # A quick rejection is not evidence that the actual read timed out.
            assert 7 <= elapsed < 20, ("unexpected socket timeout", elapsed)
            assert encrypted, "TLS must finish before the silent greeting"
        verbs = [command for command, _ in commands]
        assert all(tls for command, tls in commands if command in ("AUTH", "MAIL", "RCPT", "DATA"))
        if scenario != "no-starttls":
            assert sni == [name], (mode, scenario, sni)
        if scenario == "valid":
            assert encrypted and encrypted[0] in ("TLSv1.2", "TLSv1.3")
            assert verbs.count("AUTH") == verbs.count("MAIL") == verbs.count("RCPT") == verbs.count("DATA") == 1
            assert verbs.index("AUTH") < verbs.index("MAIL") < verbs.index("DATA")
            if mode == "starttls":
                assert verbs.index("STARTTLS") < verbs.index("AUTH")
        else:
            assert not any(command in verbs for command in ("MAIL", "RCPT", "DATA"))
            assert ("AUTH" in verbs) == (scenario == "bad-auth")
        print(f"{mode}/{scenario}: qualified", flush=True)
    finally:
        listener.close()
        thread.join(1)


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="symsvel-smtp-tls-") as directory:
        ca, cert, key = certificates(pathlib.Path(directory))
        for mode in ("implicit", "starttls"):
            for scenario in ("valid", "wrong-name", "untrusted", "no-auth", "bad-auth"):
                qualify(ca, cert, key, mode, scenario)
        qualify(ca, cert, key, "starttls", "no-starttls")
        qualify(ca, cert, key, "implicit", "silent-greeting")
