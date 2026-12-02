"""Stand-in for the provider's verify URL in e2e runs: token "good" passes."""
import sys
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import parse_qs


class H(BaseHTTPRequestHandler):
    def do_POST(self):
        body = parse_qs(self.rfile.read(int(self.headers.get('Content-Length', 0))).decode())
        ok = body.get('response', [''])[0] == 'good' and body.get('secret', [''])[0] == 'e2e-secret'
        out = b'{"success": true}' if ok else b'{"success": false}'
        self.send_response(200); self.send_header('Content-Type', 'application/json'); self.end_headers(); self.wfile.write(out)

    def log_message(self, *a):
        pass


HTTPServer(('127.0.0.1', int(sys.argv[1]) if len(sys.argv) > 1 else 8040), H).serve_forever()
