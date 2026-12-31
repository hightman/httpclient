#!/usr/bin/env python3
import http.server
import ssl
import subprocess
import sys
import tempfile
import threading
from pathlib import Path

class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'
    def log_message(self, *args): pass
    def do_GET(self):
        body = str(self.client_address[1]).encode()
        self.send_response(200)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

with tempfile.TemporaryDirectory() as tmp:
    cert = Path(tmp)/'cert.pem'; key = Path(tmp)/'key.pem'
    subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=one.test','-addext','subjectAltName=DNS:one.test,DNS:two.test','-keyout',str(key),'-out',str(cert)],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    http_server = http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler)
    https = http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler)
    tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); tls.load_cert_chain(cert,key)
    https.socket = tls.wrap_socket(https.socket,server_side=True)
    for server in (http_server,https): threading.Thread(target=server.serve_forever,daemon=True).start()
    sys.exit(subprocess.call([sys.argv[1] if len(sys.argv)>1 else 'php',str(Path(__file__).with_suffix('.php')),str(http_server.server_port),str(https.server_port),str(cert)]))
