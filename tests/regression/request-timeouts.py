#!/usr/bin/env python3
import http.server
import subprocess
import sys
import threading
import time
from pathlib import Path
class Handler(http.server.BaseHTTPRequestHandler):
    redirect_destination_requested = threading.Event()
    protocol_version='HTTP/1.1'
    def log_message(self,*args): pass
    def do_GET(self):
        try:
            if self.path=='/stalled-redirect':
                self.send_response(302)
                self.send_header('Location','/stalled-destination')
                self.send_header('Content-Length','1')
                self.end_headers();self.wfile.flush()
                time.sleep(.6)
                self.close_connection=True
                return
            if self.path=='/stalled-destination':
                self.redirect_destination_requested.set()
            if self.path=='/complete-redirect':
                self.send_response(302)
                self.send_header('Location','/ok')
                self.send_header('Content-Length','0')
                self.end_headers()
                return
            if self.path=='/stall': time.sleep(.7)
            if self.path=='/trickle':
                self.send_response(200);self.send_header('Content-Length','6');self.end_headers()
                for char in b'abcdef': self.wfile.write(bytes([char]));self.wfile.flush();time.sleep(.07)
                return
            body=b'ok';self.send_response(200);self.send_header('Content-Length','2');self.end_headers();self.wfile.write(body)
        except OSError: pass
server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler)
threading.Thread(target=server.serve_forever,daemon=True).start()
result=subprocess.call([sys.argv[1] if len(sys.argv)>1 else 'php',str(Path(__file__).with_suffix('.php')),str(server.server_port)])
if Handler.redirect_destination_requested.is_set():
    print('FAIL: stalled redirect destination received a request',file=sys.stderr)
    sys.exit(1)
if result==0:
    print('OK stalled redirect destination received no request')
sys.exit(result)
