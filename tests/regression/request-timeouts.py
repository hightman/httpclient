#!/usr/bin/env python3
import http.server
import subprocess
import sys
import threading
import time
from pathlib import Path
class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version='HTTP/1.1'
    def log_message(self,*args): pass
    def do_GET(self):
        try:
            if self.path=='/stall': time.sleep(.7)
            if self.path=='/trickle':
                self.send_response(200);self.send_header('Content-Length','6');self.end_headers()
                for char in b'abcdef': self.wfile.write(bytes([char]));self.wfile.flush();time.sleep(.07)
                return
            body=b'ok';self.send_response(200);self.send_header('Content-Length','2');self.end_headers();self.wfile.write(body)
        except OSError: pass
server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler)
threading.Thread(target=server.serve_forever,daemon=True).start()
sys.exit(subprocess.call([sys.argv[1] if len(sys.argv)>1 else 'php',str(Path(__file__).with_suffix('.php')),str(server.server_port)]))
