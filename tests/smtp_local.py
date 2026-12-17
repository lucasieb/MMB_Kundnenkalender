"""Local SMTP contract only. Never load mailbox credentials or contact an external host."""
import pathlib
import shutil
import socketserver
import subprocess
import tempfile
import threading

class SMTP(socketserver.StreamRequestHandler):
    def handle(self):
        def reply(line):
            self.wfile.write((line+'\r\n').encode())
        reply('220 localhost')
        while raw:=self.rfile.readline():
            command=raw.split()[0].upper()
            if command==b'EHLO':
                reply('250-localhost\r\n250 AUTH LOGIN')
            elif command==b'AUTH':
                reply('334 VXNlcm5hbWU6')
                self.rfile.readline()
                reply('334 UGFzc3dvcmQ6')
                self.rfile.readline()
                reply('535 Authentication credentials invalid' if self.server.mode=='auth' else '235 Accepted')
            elif command==b'DATA':
                reply('354 Start mail input')
                while self.rfile.readline() not in (b'.\r\n',b''):
                    pass
                self.server.data_count+=1
                if self.server.mode=='drop':
                    return
                reply('250 OK')
            elif command==b'QUIT':
                reply('221 Bye')
                return
            else:
                reply('250 OK')

root=pathlib.Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as tmp, socketserver.TCPServer(('127.0.0.1',0),SMTP) as server:
    shutil.copy(root/'mailer.php',tmp)
    shutil.copytree(root/'lib',pathlib.Path(tmp)/'lib')
    (pathlib.Path(tmp)/'config.mail.php').write_text("""<?php return [
      'host'=>'127.0.0.1','port'=>%d,'username'=>'fixture','password'=>'fixture',
      'from_name'=>'Fixture','from_email'=>'test@example.invalid','encryption'=>'local',
      'sent_archive_enabled'=>false];""" % server.server_address[1])
    threading.Thread(target=server.serve_forever,daemon=True).start()
    try:
        for mode,expected,data in [('auth','auth',0),('drop','unknown',1),('success','sent',1)]:
            server.mode=mode
            server.data_count=0
            result=subprocess.run(['php','-r',"""function dispatch(){require_once 'mailer.php';
             return sendMail('test@example.invalid','Test','Test')?'sent':mmb_failure_phase();}
             echo dispatch();"""],cwd=tmp,timeout=10,capture_output=True,text=True,check=True)
            assert result.stdout==expected and server.data_count==data,(mode,result.stdout,result.stderr)
            print('PASS: SMTP',mode,'DATA count',data)
    finally:
        server.shutdown()
