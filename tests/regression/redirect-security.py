#!/usr/bin/env python3
import http.server
import json
import subprocess
import sys
import threading
from pathlib import Path

class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version='HTTP/1.1'
    def log_message(self,*args): pass
    def do_POST(self): self.do_GET()
    def do_GET(self):
        data=self.rfile.read(int(self.headers.get('Content-Length','0'))).decode()
        redirects={'/cross':(302,'http://127.0.0.1:%d/echo'%self.server.server_port),'/a/b/relative':(307,'../../echo?ok=1'),'/a/b/item-dot':(302,'.'),'/a/b/item-dotdot':(302,'..'),'/a/b/':(302,'child'),'/a/':(302,'child'),'/credentials?keep=1':(302,'/echo'),'/303':(303,'/echo'),'/308':(308,'/echo'),'/loop':(302,'/loop'),'/invalid':(302,'file:///etc/passwd')}
        if self.path in redirects:
            status,where=redirects[self.path];self.send_response(status);self.send_header('Location',where);self.send_header('Content-Length','0');self.end_headers();return
        body=json.dumps(dict(auth=self.headers.get('Authorization'),referer=self.headers.get('Referer'),cookie=self.headers.get('Cookie'),method=self.command,path=self.path,data=data)).encode()
        self.send_response(200);self.send_header('Content-Length',str(len(body)));self.send_header('Content-Type','application/json');self.end_headers();self.wfile.write(body)
server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler)
threading.Thread(target=server.serve_forever,daemon=True).start()
sys.exit(subprocess.call([sys.argv[1] if len(sys.argv)>1 else 'php',str(Path(__file__).with_suffix('.php')),str(server.server_port)]))
