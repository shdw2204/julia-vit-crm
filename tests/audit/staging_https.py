"""Loopback TLS frontend that proxies real requests into the staging PHP router."""
from http.client import HTTPConnection
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import ssl
import sys

work = Path(sys.argv[1])
php_port, tls_port = map(int, sys.argv[2:])


class StagingHandler(BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path.startswith("/auth/login?") and (work / "fail-login").exists():
            data = work / "home/domains/kozer1234.xsph.ru/crm_app/julia_vit_crm/writable"
            (data / "after-switch").write_text("during failed release")
            self.send_error(503)
            return
        connection = HTTPConnection("127.0.0.1", php_port, timeout=5)
        try:
            connection.request("GET", self.path, headers={"Host": self.headers["Host"]})
            response = connection.getresponse()
            body = response.read()
        finally:
            connection.close()
        self.send_response(response.status)
        self.send_header("Content-Type", response.getheader("Content-Type", "text/plain"))
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)


server = ThreadingHTTPServer(("127.0.0.1", tls_port), StagingHandler)
tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
tls.load_cert_chain(work / "tls.crt", work / "tls.key")
server.socket = tls.wrap_socket(server.socket, server_side=True)
server.serve_forever()
