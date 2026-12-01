/**
 * A local SMTP server that records the envelope of every message it accepts (tests/Support/smtp_recording_server.php),
 * with the mailer settings pointed at it: the e2e counterpart of the PHPUnit RecordsSmtpEnvelope concern.
 *
 * The recorder lives for at most 30 seconds, so start it right before the request that sends mail and stop() it after.
 *
 * The recorder runs next to Playwright. When the app runs somewhere else (tests/E2E/docker-e2e.sh serves it from a
 * container), E2E_SMTP_LISTEN is the address the recorder listens on and E2E_SMTP_HOST the name the app reaches it by.
 */

import { spawn } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { setSetting } from './quotes.js';

const RECORDER = path.resolve('tests/Support/smtp_recording_server.php');
const LISTEN_ADDRESS = process.env.E2E_SMTP_LISTEN || '127.0.0.1';
const APP_VISIBLE_HOST = process.env.E2E_SMTP_HOST || '127.0.0.1';

export async function startSmtpRecorder(settings = {}) {
  const logFile = path.join(os.tmpdir(), `smtp-envelope-${process.pid}-${Date.now()}.log`);
  const server = spawn('php', [RECORDER, logFile, LISTEN_ADDRESS], { stdio: ['ignore', 'pipe', 'pipe'] });

  const port = await new Promise((resolve, reject) => {
    let banner = '';
    server.stdout.on('data', (chunk) => {
      banner += chunk.toString();
      const match = banner.match(/^PORT:(\d+)/);
      if (match) resolve(Number(match[1]));
    });
    server.once('error', reject);
    server.once('exit', (code) => reject(new Error(`the recording SMTP server exited (${code}) before reporting its port`)));
  });

  const mailer = {
    email_send_method: 'smtp',
    smtp_server_address: APP_VISIBLE_HOST,
    smtp_port: String(port),
    smtp_security: '',
    smtp_authentication: '0',
    smtp_mail_from: 'billing@company.test',
    email_pdf_attachment: '0',
    ...settings,
  };
  for (const [key, value] of Object.entries(mailer)) setSetting(key, value);

  return {
    port,
    /** `{ to, from }`: the addresses of every RCPT TO and MAIL FROM the server accepted so far. */
    envelope() {
      const lines = fs.existsSync(logFile) ? fs.readFileSync(logFile, 'utf8').split('\n').filter(Boolean) : [];
      const addresses = (kind) => lines.filter((line) => line.startsWith(`${kind} `)).map((line) => line.slice(kind.length + 1));

      return { to: addresses('TO'), from: addresses('FROM') };
    },
    stop() {
      server.kill();
      fs.rmSync(logFile, { force: true });
    },
  };
}
