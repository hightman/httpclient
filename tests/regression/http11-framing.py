#!/usr/bin/env python3
import gzip
import http.server
import subprocess
import sys
import threading
import time
from pathlib import Path

class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'
    bad_redirect_target_hits = 0
    def log_message(self,*args): pass
    def do_PATCH(self): self.do_GET()
    def do_POST(self): self.do_GET()
    def do_GET(self):
        body = self.rfile.read(int(self.headers.get('Content-Length','0')))
        if self.path == '/chunk':
            for piece in (b'HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n',b'5\r\nhe',b'llo\r',b'\n0\r\n',b'X-Test: ye',b's\r\n',b'\r\n'):
                self.wfile.write(piece); self.wfile.flush(); time.sleep(.01)
            return
        if self.path == '/bad':
            self.wfile.write(b'HTTP/1.1 200 OK\r\nContent-Length: 2\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n'); return
        if self.path == '/bad-redirect':
            self.wfile.write(b'HTTP/1.1 302 Found\r\nLocation: /bad-redirect-target\r\nContent-Length: 2\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n'); return
        if self.path == '/bad-redirect-target':
            Handler.bad_redirect_target_hits += 1
        if self.path == '/bad-redirect-count':
            body = str(Handler.bad_redirect_target_hits).encode('ascii')
        if self.path == '/good-redirect':
            self.send_response(302);self.send_header('Location','/echo');self.send_header('Content-Length','0');self.end_headers(); return
        if self.path == '/callback-error-redirect':
            self.send_response(302);self.send_header('Location','/bad-redirect-target');self.send_header('Content-Length','0');self.end_headers(); return
        if self.path == '/103': self.wfile.write(b'HTTP/1.1 103 Early Hints\r\nLink: </style>\r\n\r\n')
        if self.path in ('/204','/304'):
            self.send_response(int(self.path[1:])); self.end_headers(); return
        if self.path == '/gzip':
            body=gzip.compress(b'hello');self.send_response(200);self.send_header('Content-Encoding','gzip')
        else:
            body=body or b'hello';self.send_response(200)
        self.send_header('Content-Length',str(len(body)));self.end_headers();self.wfile.write(body)

server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler)
threading.Thread(target=server.serve_forever,daemon=True).start()
sys.exit(subprocess.call([sys.argv[1] if len(sys.argv)>1 else 'php',str(Path(__file__).with_suffix('.php')),str(server.server_port)]))
