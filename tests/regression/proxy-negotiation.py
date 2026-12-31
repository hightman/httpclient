#!/usr/bin/env python3
"""Dependency-free loopback integration fixtures. Not a production proxy."""
import http.server
import json
import os
import select
import socket
import socketserver
import ssl
import struct
import subprocess
import sys
import tempfile
import threading
import time
from pathlib import Path

class Server(http.server.ThreadingHTTPServer):
    daemon_threads = True
    allow_reuse_address = True

class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'
    def log_message(self, *args): pass
    def do_GET(self):
        if self.path == '/delayed':
            time.sleep(.08)
        body = b'proxy ok'
        self.send_response(200); self.send_header('Content-Length',str(len(body)))
        self.send_header('Connection','close'); self.end_headers(); self.wfile.write(body)
        self.close_connection = True

class Proxy(socketserver.ThreadingTCPServer):
    daemon_threads = True
    allow_reuse_address = True
    expected_credentials = {(b'user', b'pass')}
    forced_method = None
    last_methods = b''
    connect_attempts = 0

class SlowTunnel(socketserver.BaseRequestHandler):
    def handle(self):
        self.request.settimeout(2)
        with self.request.makefile('rb') as stream:
            for line in stream:
                if line == b'\r\n':
                    break
        self.request.sendall(b'HTTP/1.1 200 Connection Established\r\n\r\n')
        time.sleep(1.2)


class ProxyHandler(socketserver.BaseRequestHandler):
    def readn(self, n):
        buf = b''
        while len(buf) < n:
            part = self.request.recv(n-len(buf))
            if not part: raise EOFError
            buf += part
        return buf
    def readz(self):
        buf = b''
        while True:
            b = self.readn(1)
            if b == b'\x00': return buf
            buf += b
    def fragments(self, data):
        for b in data:
            self.request.sendall(bytes([b])); time.sleep(.001)
    def handle(self):
        self.request.settimeout(10)
        try:
            first = self.readn(1)
            if first == b'C':
                line = first
                while not line.endswith(b'\r\n\r\n'):
                    line += self.readn(1)
                authority = line.split(b' ')[1].decode()
                host, port = authority.rsplit(':', 1)
                reply = b'HTTP/1.1 200 Connection Established\r\n\r\n'
            elif first == b'\x04':
                version, port, addr = struct.unpack('!BH4s', self.readn(7)); assert version == 1
                self.readz(); host = socket.inet_ntoa(addr)
                if addr == b'\0\0\0\1': host = self.readz().decode()
                reply = b'\0\x5a' + b'\0'*6
            elif first == b'\x05':
                n = self.readn(1)[0]; methods = self.readn(n)
                self.server.last_methods = methods
                auth = self.server.forced_method
                if auth is None:
                    auth = 2 if 2 in methods else 0
                self.fragments(bytes([5, auth]))
                if auth:
                    assert self.readn(1) == b'\x01'
                    user = self.readn(self.readn(1)[0]); password = self.readn(self.readn(1)[0]); assert (user, password) in self.server.expected_credentials
                    self.fragments(b'\x01\x00')
                ver, cmd, reserved, atyp = self.readn(4); assert (ver,cmd,reserved)==(5,1,0)
                host = socket.inet_ntoa(self.readn(4)) if atyp == 1 else self.readn(self.readn(1)[0]).decode()
                port = struct.unpack('!H',self.readn(2))[0]
                self.server.connect_attempts += 1
                reply = b'\x05\x00\x00\x03\x09localhost\x00\x00'
            else: return
            if host.strip('[]') not in ('127.0.0.1','localhost'): return
            with socket.create_connection(('127.0.0.1', int(port)),timeout=10) as dest:
                self.fragments(reply)
                self.request.settimeout(None); dest.settimeout(None)
                while True:
                    readable, _, _ = select.select([self.request,dest],[],[],10)
                    if not readable: return
                    for src in readable:
                        data = src.recv(65536)
                        if not data: return
                        (dest if src is self.request else self.request).sendall(data)
        except (EOFError, OSError, AssertionError): return

with tempfile.TemporaryDirectory() as tmp:
    cert = Path(tmp)/'cert.pem'; key=Path(tmp)/'key.pem'
    subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=example.test','-addext','subjectAltName=DNS:example.test,DNS:other.test,DNS:localhost','-keyout',str(key),'-out',str(cert)],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    http_server=Server(('127.0.0.1',0), Handler); https=Server(('127.0.0.1',0),Handler)
    context=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); context.load_cert_chain(cert,key); https.socket=context.wrap_socket(https.socket,server_side=True)
    proxy=Proxy(('127.0.0.1',0),ProxyHandler)
    special_proxy=Proxy(('127.0.0.1',0),ProxyHandler)
    special_proxy.expected_credentials = {(b'user', b'a%40b'), (b'u%25:@/?# +', b'a%40b:@/?# +')}
    downgrade_proxy=Proxy(('127.0.0.1',0),ProxyHandler)
    downgrade_proxy.forced_method = 0
    stalled = Proxy(('127.0.0.1', 0), SlowTunnel)
    for server in (http_server,https,proxy,special_proxy,downgrade_proxy,stalled):
        threading.Thread(target=server.serve_forever,daemon=True).start()
    php=sys.argv[1] if len(sys.argv)>1 else 'php'
    result = subprocess.call([php,str(Path(__file__).with_suffix('.php')),str(http_server.server_port),str(https.server_port),str(proxy.server_address[1]),str(cert),tmp,str(special_proxy.server_address[1]),str(downgrade_proxy.server_address[1]),str(stalled.server_address[1])])
    if result == 0:
        assert downgrade_proxy.last_methods == b'\x02', 'The downgrade test must offer only username/password authentication'
        assert downgrade_proxy.connect_attempts == 0, 'Client sent a CONNECT request after the proxy selected an unoffered method'
        assert special_proxy.connect_attempts == 3, 'All credential checks must perform an authenticated CONNECT'
    sys.exit(result)
