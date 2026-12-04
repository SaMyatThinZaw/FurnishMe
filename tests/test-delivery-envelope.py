import http.client
import json
import pathlib
import socket
import subprocess
import sys
import tempfile
import time
import urllib.parse
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
PHP = sys.argv.pop(1) if len(sys.argv) > 1 else 'php'
BOUNDARY = '----FurnishMeEnvelopeRegressionBoundary'


def multipart(fields):
    body = bytearray()
    for name, value in fields.items():
        body.extend(f'--{BOUNDARY}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n'.encode())
        body.extend(value.encode('utf-8'))
        body.extend(b'\r\n')
    body.extend(f'--{BOUNDARY}--\r\n'.encode())
    return bytes(body)


class DeliveryEnvelope(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temp = tempfile.TemporaryDirectory(prefix='furnishme-envelope-')
        gate = str(ROOT / 'app/request_size.php').replace('\\', '/')
        pathlib.Path(cls.temp.name, 'index.php').write_text(
            '<?php require ' + json.dumps(gate) + '; enforce_post_size(false); '
            "header('Content-Type: application/json'); echo json_encode($_POST, JSON_UNESCAPED_UNICODE);", encoding='utf-8')
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            cls.port = sock.getsockname()[1]
        cls.server = subprocess.Popen([PHP, '-d', 'post_max_size=1M', '-d', 'display_errors=0', '-d', 'upload_tmp_dir=' + cls.temp.name, '-S', f'127.0.0.1:{cls.port}', '-t', cls.temp.name],
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', cls.port), timeout=.1):
                    break
            except OSError:
                if cls.server.poll() is not None:
                    raise RuntimeError('PHP fixture server failed')
                time.sleep(.05)
        else:
            raise RuntimeError('PHP fixture server did not start')

    @classmethod
    def tearDownClass(cls):
        cls.server.terminate()
        cls.server.wait(timeout=10)
        cls.temp.cleanup()

    def send(self, body, content_type):
        connection = http.client.HTTPConnection('127.0.0.1', self.port, timeout=10)
        connection.request('POST', '/', body, {'Content-Type': content_type})
        response = connection.getresponse()
        payload = response.read()
        connection.close()
        return response.status, payload

    def test_forms_and_real_php_parsing(self):
        for path, marker in [('public/checkout.php', 'id="checkout-details"'),
                             ('components/customer_order_document.php', 'customer-order-delivery-form')]:
            source = (ROOT / path).read_text(encoding='utf-8')
            form = next(line for line in source.splitlines() if '<form ' in line and marker in line)
            self.assertIn('method="post"', form)
            self.assertIn('enctype="multipart/form-data"', form)
        common = {'csrf_token': 'a' * 64, 'recipient_name': 'Customer', 'phone_number': '09123456789'}
        cases = {
            'burmese': ('\u1000' * 4000, '\u1001' * 4000),
            'ascii': ('A' * 4000, 'B' * 4000),
            'supplementary': ('\U0001f600' * 2000, '\U0001f642' * 2000),
            'multiline_reserved': ('First line\r\nA & B=100% + #', 'Note\r\nsecond & third=ok')}
        for form, hidden in [('checkout', {'checkout_token': 'b' * 64}), ('delivery', {'delivery_version': 'c' * 64})]:
            for label, (address, notes) in cases.items():
                fields = {**common, **hidden, 'delivery_address': address, 'delivery_notes': notes}
                raw = urllib.parse.urlencode(fields).encode('ascii')
                body = multipart(fields)
                print(f'{form} {label}: urlencoded={len(raw)} multipart={len(body)} bytes')
                self.assertLessEqual(len(body), 65536)
                status, data = self.send(body, f'multipart/form-data; boundary={BOUNDARY}')
                self.assertEqual(status, 200)
                self.assertEqual(json.loads(data), fields)
        fields = {**common, 'checkout_token': 'b' * 64, 'delivery_address': 'Test', 'delivery_notes': 'A & B'}
        status, data = self.send(urllib.parse.urlencode(fields).encode(), 'application/x-www-form-urlencoded')
        self.assertEqual(status, 200)
        self.assertEqual(json.loads(data), fields)
        self.assertEqual(self.send(multipart({'x': 'a' * 65536}), f'multipart/form-data; boundary={BOUNDARY}')[0], 413)
        self.assertEqual(self.send(b'x=' + b'a' * 65536, 'application/x-www-form-urlencoded')[0], 413)


if __name__ == '__main__':
    unittest.main()
