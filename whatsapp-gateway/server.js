import express from 'express';
import cors from 'cors';
import dotenv from 'dotenv';
import pino from 'pino';
import qrcode from 'qrcode';
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import makeWASocket, {
    useMultiFileAuthState,
    DisconnectReason,
    fetchLatestBaileysVersion,
} from '@whiskeysockets/baileys';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

// Load whatsapp-gateway/.env first, then backfill missing values from parent Laravel .env
dotenv.config({ path: path.join(__dirname, '.env') });
dotenv.config({ path: path.resolve(__dirname, '../.env'), override: false });

const PORT = parseInt(process.env.PORT || '8082', 10);
const HOST = process.env.HOST || '127.0.0.1';
const IS_PRODUCTION = (process.env.APP_ENV || process.env.NODE_ENV || '').toLowerCase() === 'production';
const GATEWAY_SECRET =
    process.env.GATEWAY_SECRET ||
    process.env.WHATSAPP_GATEWAY_SECRET ||
    (IS_PRODUCTION ? '' : 'tedallal_wa_dev_only_key');

if (!GATEWAY_SECRET) {
    console.error('FATAL: WHATSAPP_GATEWAY_SECRET / GATEWAY_SECRET must be configured in production.');
    process.exit(1);
}

function resolveWebhookUrl() {
    if (process.env.LARAVEL_WEBHOOK_URL) {
        return process.env.LARAVEL_WEBHOOK_URL;
    }
    const appUrl = (process.env.APP_URL || '').trim().replace(/\/+$/, '');
    if (appUrl && /^https?:\/\//i.test(appUrl) && !appUrl.includes('localhost')) {
        return `${appUrl}/api/whatsapp/webhook`;
    }
    return 'http://127.0.0.1:8000/api/whatsapp/webhook';
}

const LARAVEL_WEBHOOK_URL = resolveWebhookUrl();

const logger = pino({ level: process.env.LOG_LEVEL || 'info' });
const baileysLogger = pino({ level: 'silent' });

const sessions = new Map();
const startingPromises = new Map();
const gatewaySentMessageIds = new Map(); // msgId -> expiresAt
const recentBotReplies = new Map(); // phoneOrJid -> Array<{ text: string, expiresAt: number }>
const gatewayTelemetry = {
    lastInboundAt: null,
    lastReplyAt: null,
    lastHeartbeatAt: null,
    lastProbeAt: null,
    lastWebhookError: null,
    lastWebhookStatus: null,
};

const SYNC_HEARTBEAT_PREFIX = '🔄 [تدلّل] نبضة تزامن تلقائية';
const PLATFORM_SYNC_HEARTBEAT_ENABLED = (process.env.WHATSAPP_SYNC_HEARTBEAT_ENABLED || 'true').toLowerCase() !== 'false';
const PLATFORM_SYNC_HEARTBEAT_HOURS = Math.max(1, parseInt(process.env.WHATSAPP_SYNC_HEARTBEAT_HOURS || '12', 10) || 12);

function isSyncHeartbeatText(text) {
    return String(text || '').trim().startsWith(SYNC_HEARTBEAT_PREFIX);
}

function rememberGatewayOutbound(msgId, jid, phoneDigits, text) {
    const now = Date.now();
    if (msgId) {
        gatewaySentMessageIds.set(msgId, now + 15 * 60 * 1000);
    }
    const cleanText = String(text || '').trim();
    if (cleanText) {
        const keys = [jid, phoneDigits].filter(Boolean);
        for (const k of keys) {
            const list = (recentBotReplies.get(k) || []).filter((item) => item.expiresAt > now);
            list.push({ text: cleanText, expiresAt: now + 60 * 1000 });
            recentBotReplies.set(k, list.slice(-10));
        }
    }
}

function isGatewayOutboundEcho(msgId, jid, phoneDigits, text) {
    const now = Date.now();
    for (const [id, exp] of gatewaySentMessageIds.entries()) {
        if (exp <= now) gatewaySentMessageIds.delete(id);
    }
    if (msgId && gatewaySentMessageIds.has(msgId)) {
        gatewaySentMessageIds.delete(msgId);
        return true;
    }
    const cleanText = String(text || '').trim();
    if (!cleanText) return false;
    for (const k of [jid, phoneDigits].filter(Boolean)) {
        const list = (recentBotReplies.get(k) || []).filter((item) => item.expiresAt > now);
        recentBotReplies.set(k, list);
        if (list.some((item) => item.text === cleanText)) {
            return true;
        }
    }
    return false;
}

/**
 * Recursively unwrap ephemeral / viewOnce / edited WhatsApp message wrappers and extract text or captions.
 */
function extractIncomingMessageText(rawMessage) {
    let msg = rawMessage;
    let depth = 0;
    while (msg && depth < 6) {
        if (msg.ephemeralMessage?.message) {
            msg = msg.ephemeralMessage.message;
        } else if (msg.viewOnceMessage?.message) {
            msg = msg.viewOnceMessage.message;
        } else if (msg.viewOnceMessageV2?.message) {
            msg = msg.viewOnceMessageV2.message;
        } else if (msg.viewOnceMessageV2Extension?.message) {
            msg = msg.viewOnceMessageV2Extension.message;
        } else if (msg.documentWithCaptionMessage?.message) {
            msg = msg.documentWithCaptionMessage.message;
        } else if (msg.editedMessage?.message?.protocolMessage?.editedMessage) {
            msg = msg.editedMessage.message.protocolMessage.editedMessage;
        } else if (msg.editedMessage?.message) {
            msg = msg.editedMessage.message;
        } else {
            break;
        }
        depth++;
    }
    if (!msg) return '';

    return (
        msg.conversation ||
        msg.extendedTextMessage?.text ||
        msg.imageMessage?.caption ||
        msg.videoMessage?.caption ||
        msg.documentMessage?.caption ||
        msg.buttonsResponseMessage?.selectedDisplayText ||
        msg.listResponseMessage?.title ||
        msg.templateButtonReplyMessage?.selectedDisplayText ||
        ''
    );
}

/**
 * Resolve real phone digits even when modern WhatsApp delivers DMs using @lid JIDs.
 */
async function resolvePhoneDigitsFromMsg(sock, msg) {
    const remoteJid = String(msg?.key?.remoteJid || '');
    const candidates = [
        msg?.key?.remoteJidAlt,
        msg?.key?.senderPn,
        msg?.key?.participantPn,
        msg?.key?.participant,
    ].filter(Boolean);

    for (const candidate of candidates) {
        const str = String(candidate);
        if (!str.endsWith('@lid')) {
            const normalized = normalizeWhatsAppDigits(str.split('@')[0].split(':')[0]);
            if (normalized.length >= 8 && normalized.length <= 15) {
                return normalized;
            }
        }
    }

    if (remoteJid.endsWith('@lid')) {
        try {
            const pnJid = await sock?.signalRepository?.lidMapping?.getPNForLID?.(remoteJid);
            if (pnJid) {
                const normalized = normalizeWhatsAppDigits(String(pnJid).split('@')[0].split(':')[0]);
                if (normalized.length >= 8 && normalized.length <= 15) {
                    return normalized;
                }
            }
        } catch (_) {}
    }

    const raw = remoteJid.split('@')[0].split(':')[0];
    return normalizeWhatsAppDigits(raw) || raw;
}

/**
 * Convert Arabic-Indic and Eastern Arabic-Indic digits to ASCII and normalize for WhatsApp JID.
 */
function normalizeWhatsAppDigits(rawPhone) {
    const map = {
        '٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4',
        '٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9',
        '۰': '0', '۱': '1', '۲': '2', '۳': '3', '۴': '4',
        '۵': '5', '۶': '6', '۷': '7', '۸': '8', '۹': '9',
    };

    const ascii = String(rawPhone || '').replace(/[٠-٩۰-۹]/g, (ch) => map[ch] || ch);
    let digits = ascii.replace(/[^0-9]/g, '');
    if (!digits) return '';

    while (digits.startsWith('00')) {
        digits = digits.substring(2);
    }

    for (const cc of ['963', '966', '971', '962', '964', '965', '974', '973', '968', '961', '20']) {
        if (digits.startsWith(`${cc}0`) && digits.length >= cc.length + 8) {
            digits = cc + digits.substring(cc.length + 1);
            break;
        }
    }

    if (digits.startsWith('09') && digits.length === 10) {
        return '963' + digits.substring(1);
    }
    if (digits.startsWith('9') && digits.length === 9) {
        return '963' + digits;
    }

    return digits;
}

/**
 * Normalize session identifier: either 'platform' (for Super Admin / Platform Owner) or numeric restaurant ID
 */
function normalizeSessionId(id) {
    if (!id) return 'platform';
    const str = String(id).trim().toLowerCase();
    if (str === 'platform' || str === 'super_admin' || str === 'superadmin' || str === '0') {
        return 'platform';
    }
    const num = parseInt(str, 10);
    return isNaN(num) ? str : num;
}

function getSessionDirPath(sessionId) {
    const sId = normalizeSessionId(sessionId);
    const folderName = (sId === 'platform') ? 'platform' : `restaurant_${sId}`;
    return path.join(__dirname, 'storage', 'sessions', folderName);
}

function isValidCredsFile(filePath) {
    try {
        if (!fs.existsSync(filePath)) return false;
        const parsed = JSON.parse(fs.readFileSync(filePath, 'utf8'));
        return Boolean(parsed && typeof parsed === 'object');
    } catch (_) {
        return false;
    }
}

function hasStoredCreds(sessionId) {
    const dir = getSessionDirPath(sessionId);
    return isValidCredsFile(path.join(dir, 'creds.json')) || isValidCredsFile(path.join(dir, 'creds.backup.json'));
}

function ensureCredsIntegrity(sessionId) {
    const dir = getSessionDirPath(sessionId);
    const primary = path.join(dir, 'creds.json');
    const backup = path.join(dir, 'creds.backup.json');
    if (!isValidCredsFile(primary) && isValidCredsFile(backup)) {
        try {
            fs.copyFileSync(backup, primary);
            logger.warn({ sessionId }, 'Restored corrupted/missing creds.json from atomic creds.backup.json');
        } catch (err) {
            logger.error({ err: err?.message, sessionId }, 'Failed to restore creds.backup.json');
        }
    }
}

function backupSessionCreds(sessionId) {
    const dir = getSessionDirPath(sessionId);
    const primary = path.join(dir, 'creds.json');
    const backup = path.join(dir, 'creds.backup.json');
    const tmp = path.join(dir, 'creds.backup.json.tmp');
    if (!isValidCredsFile(primary)) return;
    try {
        fs.copyFileSync(primary, tmp);
        fs.renameSync(tmp, backup);
    } catch (_) {
        try {
            if (fs.existsSync(tmp)) fs.unlinkSync(tmp);
        } catch (_) {}
    }
}

function loadHeartbeatKey(sessionId) {
    try {
        const keyPath = path.join(getSessionDirPath(sessionId), 'heartbeat-key.json');
        if (!fs.existsSync(keyPath)) return null;
        const parsed = JSON.parse(fs.readFileSync(keyPath, 'utf8'));
        return parsed && parsed.id && parsed.remoteJid ? parsed : null;
    } catch (_) {
        return null;
    }
}

function saveHeartbeatKey(sessionId, msgKey) {
    if (!msgKey?.id || !msgKey?.remoteJid) return;
    try {
        const dir = getOrCreateSessionDir(sessionId);
        fs.writeFileSync(path.join(dir, 'heartbeat-key.json'), JSON.stringify(msgKey));
    } catch (_) {}
}

function getOrCreateSessionDir(sessionId) {
    const dir = getSessionDirPath(sessionId);
    if (!fs.existsSync(dir)) {
        fs.mkdirSync(dir, { recursive: true });
    }
    return dir;
}

function cleanSessionDir(sessionId) {
    const dir = getSessionDirPath(sessionId);
    if (fs.existsSync(dir)) {
        try {
            fs.rmSync(dir, { recursive: true, force: true });
        } catch (err) {
            logger.error({ err, sessionId }, 'Failed to remove session directory');
        }
    }
}

function teardownExistingSocket(sessionData) {
    if (!sessionData) return;
    if (sessionData.keepAliveTimer) {
        clearInterval(sessionData.keepAliveTimer);
        sessionData.keepAliveTimer = null;
    }
    if (sessionData.syncHeartbeatTimer) {
        clearTimeout(sessionData.syncHeartbeatTimer);
        sessionData.syncHeartbeatTimer = null;
    }
    if (sessionData.reconnectTimer) {
        clearTimeout(sessionData.reconnectTimer);
        sessionData.reconnectTimer = null;
    }
    if (sessionData.sock) {
        try {
            sessionData.sock.ev.removeAllListeners();
            sessionData.sock.ws?.close?.();
            sessionData.sock.end?.(undefined);
        } catch (_) {}
        sessionData.sock = null;
    }
}

async function notifyLaravel(payload) {
    if (!LARAVEL_WEBHOOK_URL) return null;

    for (let attempt = 1; attempt <= 2; attempt++) {
        try {
            const res = await fetch(LARAVEL_WEBHOOK_URL, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'User-Agent': 'Tedallal-WhatsApp-Gateway/1.0',
                    'X-Gateway-Secret': GATEWAY_SECRET,
                },
                body: JSON.stringify(payload),
                signal: AbortSignal.timeout(22000),
            });

            gatewayTelemetry.lastWebhookStatus = res.status;

            if (!res.ok) {
                const errSnippet = await res.text().catch(() => '');
                gatewayTelemetry.lastWebhookError = `HTTP ${res.status}: ${errSnippet.substring(0, 160)}`;
                logger.warn({ status: res.status, attempt, url: LARAVEL_WEBHOOK_URL, event: payload?.event, body: errSnippet.substring(0, 200) }, 'Laravel webhook returned non-200');
                if (res.status >= 500 && attempt < 2) {
                    await new Promise((r) => setTimeout(r, 1000));
                    continue;
                }
                return null;
            }

            gatewayTelemetry.lastWebhookError = null;
            return await res.json().catch(() => null);
        } catch (err) {
            gatewayTelemetry.lastWebhookStatus = 0;
            gatewayTelemetry.lastWebhookError = err?.message || 'Webhook request failed';
            logger.warn({ err: err?.message, attempt, url: LARAVEL_WEBHOOK_URL, event: payload?.event }, 'Failed to notify Laravel webhook');
            if (attempt < 2) {
                await new Promise((r) => setTimeout(r, 1000));
                continue;
            }
            return null;
        }
    }

    return null;
}

async function runSessionProbe(sessionData) {
    if (!sessionData?.sock || sessionData.status !== 'connected' || sessionData.superseded) {
        return { ok: false, reason: 'not_connected' };
    }

    try {
        await sessionData.sock.sendPresenceUpdate('available');
        const probeDigits = normalizeWhatsAppDigits(sessionData.phone || sessionData.sock.user?.id?.split(':')[0]?.split('@')[0]);
        if (probeDigits.length >= 8) {
            await Promise.race([
                sessionData.sock.onWhatsApp(probeDigits),
                new Promise((_, rej) => setTimeout(() => rej(new Error('onWhatsApp probe timeout')), 6000)),
            ]);
        }
        sessionData.consecutiveProbeFailures = 0;
        gatewayTelemetry.lastProbeAt = new Date().toISOString();
        return { ok: true };
    } catch (probeErr) {
        sessionData.consecutiveProbeFailures = (sessionData.consecutiveProbeFailures || 0) + 1;
        logger.warn({
            sessionId: sessionData.id,
            failures: sessionData.consecutiveProbeFailures,
            err: probeErr?.message,
        }, 'Session live probe failed');

        // Force clean reconnect if two consecutive server roundtrips fail on a silent half-open socket
        if (sessionData.consecutiveProbeFailures >= 2 && sessionData.sock) {
            logger.warn({ sessionId: sessionData.id }, 'Forcing socket reset after consecutive heartbeat probe failures');
            try {
                sessionData.sock.end(new Error('Heartbeat probe stalled'));
            } catch (_) {}
        }
        return { ok: false, reason: probeErr?.message || 'probe_failed' };
    }
}

async function dispatchSyncHeartbeat(sessionId, options = {}) {
    const sId = normalizeSessionId(sessionId);
    const sendSyncMessage = options.sendSyncMessage !== false;
    let session = sessions.get(sId);

    if ((!session || session.status === 'disconnected') && hasStoredCreds(sId)) {
        startSession(sId, { preserveAttempts: true }).catch(() => {});
        return { success: true, status: 'recovering', sync_message_sent: false };
    }

    if (session && session.status === 'connecting') {
        session = await waitForConnectedSession(sId, 4500);
    }

    if (!session?.sock || session.status !== 'connected' || session.superseded) {
        return { success: false, status: session?.status || 'disconnected', sync_message_sent: false };
    }

    const probe = await runSessionProbe(session);
    if (!sendSyncMessage) {
        return { success: probe.ok, status: session.status, probe_ok: probe.ok, sync_message_sent: false };
    }

    const ownDigits = normalizeWhatsAppDigits(session.phone || session.sock.user?.id?.split(':')[0]?.split('@')[0]);
    if (ownDigits.length < 8) {
        return { success: false, status: session.status, error: 'Missing own phone digits for self-chat heartbeat' };
    }

    const ownJid = `${ownDigits}@s.whatsapp.net`;
    const nowIso = new Date().toISOString();
    const syncText = `${SYNC_HEARTBEAT_PREFIX} — اتصال واتساب المنصة نشط ومتزامن (${nowIso.slice(0, 16).replace('T', ' ')} UTC)`;

    rememberGatewayOutbound(null, ownJid, ownDigits, syncText);

    let sent = null;
    let editedExisting = false;
    const savedKey = loadHeartbeatKey(sId);
    if (savedKey && savedKey.remoteJid === ownJid) {
        try {
            rememberGatewayOutbound(savedKey.id, ownJid, ownDigits, syncText);
            sent = await session.sock.sendMessage(ownJid, { text: syncText, edit: savedKey });
            editedExisting = true;
        } catch (editErr) {
            logger.debug({ sessionId: sId, err: editErr?.message }, 'In-place heartbeat edit fallback to fresh message');
        }
    }

    if (!editedExisting) {
        sent = await session.sock.sendMessage(ownJid, { text: syncText });
        if (sent?.key) {
            saveHeartbeatKey(sId, sent.key);
        }
    }

    rememberGatewayOutbound(sent?.key?.id, ownJid, ownDigits, syncText);
    backupSessionCreds(sId);

    gatewayTelemetry.lastHeartbeatAt = nowIso;
    logger.info({ sessionId: sId, to: ownDigits, msgId: sent?.key?.id, editedExisting }, 'Synchronized self-chat heartbeat dispatched');

    if (sId === 'platform') {
        await notifyLaravel({
            event: 'session.heartbeat',
            session_id: 'platform',
            phone: ownDigits,
            heartbeat_at: nowIso,
            message_id: sent?.key?.id || null,
        });
    }

    return {
        success: true,
        status: session.status,
        phone: ownDigits,
        heartbeat_at: nowIso,
        message_id: sent?.key?.id || null,
        sync_message_sent: true,
    };
}

function scheduleNextSyncHeartbeat(sessionId) {
    const sId = normalizeSessionId(sessionId);
    const sessionData = sessions.get(sId);
    if (!sessionData || sessionData.superseded || sId !== 'platform' || !PLATFORM_SYNC_HEARTBEAT_ENABLED) {
        return;
    }

    if (sessionData.syncHeartbeatTimer) {
        clearTimeout(sessionData.syncHeartbeatTimer);
    }

    const baseMs = PLATFORM_SYNC_HEARTBEAT_HOURS * 60 * 60 * 1000;
    const jitterMs = Math.floor((Math.random() - 0.5) * 30 * 60 * 1000); // +/- 15 min jitter
    const delayMs = Math.max(60 * 60 * 1000, baseMs + jitterMs);

    sessionData.syncHeartbeatTimer = setTimeout(async () => {
        if (sessionData.superseded) return;
        try {
            await dispatchSyncHeartbeat(sId, { sendSyncMessage: true });
        } catch (err) {
            logger.warn({ sessionId: sId, err: err?.message }, 'Scheduled sync heartbeat warning');
        } finally {
            scheduleNextSyncHeartbeat(sId);
        }
    }, delayMs);
}

async function startSession(sessionId, options = {}) {
    const sId = normalizeSessionId(sessionId);
    const existing = sessions.get(sId);

    if (existing?.sock && existing.status === 'connected') {
        return existing;
    }

    if (startingPromises.has(sId)) {
        return startingPromises.get(sId);
    }

    const startPromise = (async () => {
        const prevReconnectAttempts = options.preserveAttempts ? (existing?.reconnectAttempts || 0) : 0;
        teardownExistingSocket(existing);

        const sessionDir = getOrCreateSessionDir(sId);
        ensureCredsIntegrity(sId);
        const { state, saveCreds } = await useMultiFileAuthState(sessionDir);
        const { version } = await Promise.race([
            fetchLatestBaileysVersion(),
            new Promise((_, rej) => setTimeout(() => rej(new Error('Baileys version lookup timeout')), 5000)),
        ]).catch(() => ({ version: [2, 3000, 1020608698] }));

        const sessionData = {
            id: sId,
            sock: null,
            status: 'connecting',
            qr: null,
            phone: null,
            connectedAt: null,
            reconnectAttempts: prevReconnectAttempts,
            keepAliveTimer: null,
            syncHeartbeatTimer: null,
            consecutiveProbeFailures: 0,
            reconnectTimer: null,
            superseded: false,
        };
        if (existing) {
            existing.superseded = true;
        }
        sessions.set(sId, sessionData);

        const isPlatform = (sId === 'platform');
        const browserTitle = isPlatform ? 'Tedallal Executive' : 'Tedallal Restaurant';

        const sock = makeWASocket({
            version,
            auth: state,
            logger: baileysLogger,
            printQRInTerminal: false,
            browser: [browserTitle, 'Chrome', '130.0.0'],
            syncFullHistory: false,
            markOnlineOnConnect: true,
            connectTimeoutMs: 60000,
            keepAliveIntervalMs: 25000,
        });

        sessionData.sock = sock;

        let backupDebounceTimer = null;
        sock.ev.on('creds.update', async () => {
            await saveCreds();
            if (sessionData.status === 'connected') {
                clearTimeout(backupDebounceTimer);
                backupDebounceTimer = setTimeout(() => backupSessionCreds(sId), 2000);
            }
        });

        sock.ev.on('connection.update', async (update) => {
            if (sessionData.superseded) return;
            const { connection, lastDisconnect, qr } = update;

            if (qr) {
                try {
                    const qrDataUrl = await qrcode.toDataURL(qr, { margin: 2, scale: 7 });
                    sessionData.qr = qrDataUrl;
                    sessionData.status = 'scan_qr';
                    sessionData.reconnectAttempts = 0;
                    logger.info({ sessionId: sId }, `New QR generated for ${isPlatform ? 'Platform Owner' : 'restaurant'}`);
                    notifyLaravel({
                        event: 'session.qr_ready',
                        session_id: isPlatform ? 'platform' : String(sId),
                        restaurant_id: isPlatform ? null : sId,
                    }).catch(() => {});
                } catch (qrErr) {
                    logger.error({ err: qrErr, sessionId: sId }, 'Failed to generate QR data URL');
                }
            }

            if (connection === 'open') {
                sessionData.status = 'connected';
                sessionData.qr = null;
                sessionData.connectedAt = new Date().toISOString();
                sessionData.reconnectAttempts = 0;

                const userJid = sock.user?.id || '';
                const phone = userJid.split(':')[0].split('@')[0];
                sessionData.phone = phone;

                logger.info({ sessionId: sId, phone }, `${isPlatform ? 'Platform Owner' : 'Restaurant'} WhatsApp session connected successfully`);
                backupSessionCreds(sId);

                if (sessionData.keepAliveTimer) {
                    clearInterval(sessionData.keepAliveTimer);
                }
                sessionData.consecutiveProbeFailures = 0;
                sessionData.keepAliveTimer = setInterval(() => {
                    runSessionProbe(sessionData).catch(() => {});
                }, 8 * 60 * 1000);

                if (isPlatform && PLATFORM_SYNC_HEARTBEAT_ENABLED) {
                    scheduleNextSyncHeartbeat('platform');
                }

                await notifyLaravel({
                    event: 'session.connected',
                    session_id: isPlatform ? 'platform' : String(sId),
                    restaurant_id: isPlatform ? null : sId,
                    phone,
                    connected_at: sessionData.connectedAt,
                });
            }

            if (connection === 'close') {
                const statusCode = lastDisconnect?.error?.output?.statusCode;
                // Wipe credentials ONLY when WhatsApp explicitly confirms device unlink/logout (401).
                // Transient badSession (500) or 403 glitches recover using stored/backup credentials.
                const isRevokedLogout =
                    statusCode === DisconnectReason.loggedOut ||
                    statusCode === 401;
                const isConflict = statusCode === DisconnectReason.connectionReplaced || statusCode === 440;

                logger.warn({ sessionId: sId, statusCode, isRevokedLogout, isConflict }, 'Connection closed');

                if (sessionData.keepAliveTimer) {
                    clearInterval(sessionData.keepAliveTimer);
                    sessionData.keepAliveTimer = null;
                }
                if (sessionData.syncHeartbeatTimer) {
                    clearTimeout(sessionData.syncHeartbeatTimer);
                    sessionData.syncHeartbeatTimer = null;
                }

                if (isRevokedLogout) {
                    sessionData.status = 'disconnected';
                    sessionData.qr = null;
                    sessionData.phone = null;
                    sessionData.sock = null;
                    cleanSessionDir(sId);

                    await notifyLaravel({
                        event: 'session.disconnected',
                        session_id: isPlatform ? 'platform' : String(sId),
                        restaurant_id: isPlatform ? null : sId,
                    });
                    return;
                }

                if (isConflict) {
                    // Stream conflict (another socket briefly active): pause and let Watchdog/reconnect retry calmly
                    sessionData.status = 'disconnected';
                    sessionData.sock = null;
                    await notifyLaravel({
                        event: 'session.disconnected',
                        session_id: isPlatform ? 'platform' : String(sId),
                        restaurant_id: isPlatform ? null : sId,
                    });
                    return;
                }

                sessionData.reconnectAttempts = (sessionData.reconnectAttempts || 0) + 1;
                sessionData.status = 'connecting';
                const delayMs = sessionData.reconnectAttempts <= 10
                    ? Math.min(1500 * Math.pow(2, sessionData.reconnectAttempts - 1), 30000)
                    : 180000; // After initial burst, keep recovering every 3 minutes instead of dying permanently

                if (sessionData.reconnectAttempts === 11) {
                    logger.warn({ sessionId: sId, attempts: sessionData.reconnectAttempts }, 'Switching to steady 3-minute auto-reconnect recovery');
                }

                sessionData.reconnectTimer = setTimeout(() => {
                    if (sessionData.superseded) return;
                    startSession(sId, { preserveAttempts: true }).catch((reconnectErr) => {
                        logger.error({ err: reconnectErr, sessionId: sId }, 'Auto-reconnect failed');
                    });
                }, delayMs);
            }
        });

        // Inbound messages handler (Auto-responder, AI Business Consultant & Webhook)
        sock.ev.on('messages.upsert', async (m) => {
            if (m.type !== 'notify' || sessionData.superseded) return;

            for (const msg of m.messages) {
                if (!msg.message) continue;

                const senderJid = msg.key.remoteJid;
                if (!senderJid || senderJid.endsWith('@g.us') || senderJid === 'status@broadcast' || senderJid.endsWith('@broadcast')) continue;

                const text = extractIncomingMessageText(msg.message);
                if (!text.trim() || isSyncHeartbeatText(text)) continue;

                const cleanPhone = await resolvePhoneDigitsFromMsg(sock, msg);

                // Platform Owner Human Agent Takeover (Ignore messages sent by the gateway bot itself!)
                if (msg.key.fromMe) {
                    if (isGatewayOutboundEcho(msg.key.id, senderJid, cleanPhone, text)) {
                        logger.debug({ sessionId: sId, to: cleanPhone, msgId: msg.key.id }, 'Ignoring gateway-sent outbound echo');
                        continue;
                    }

                    if (isPlatform) {
                        const trimmedText = text.trim();
                        const isResumeCommand = /^(#تفعيل|#ذكاء|#تشغيل|\/resume|\/ai)$/i.test(trimmedText);

                        logger.info({ sessionId: sId, to: cleanPhone, jid: senderJid, isResumeCommand, text: trimmedText.substring(0, 35) }, 'Platform Owner sent message from device (Human Takeover Event)');

                        notifyLaravel({
                            event: isResumeCommand ? 'platform_message.owner_resumed_ai' : 'platform_message.sent_by_owner',
                            session_id: 'platform',
                            to: cleanPhone,
                            jid: senderJid,
                            text: trimmedText,
                            timestamp: msg.messageTimestamp,
                        }).catch(() => {});
                    }
                    continue;
                }

                const senderName = msg.pushName || msg.verifiedBizName || null;
                if (isPlatform) {
                    gatewayTelemetry.lastInboundAt = new Date().toISOString();
                }
                logger.info({ sessionId: sId, from: cleanPhone, jid: senderJid, senderName, text: text.substring(0, 40) }, `Inbound message to ${isPlatform ? 'Platform Owner' : 'restaurant'}`);

                const hookRes = await notifyLaravel({
                    event: isPlatform ? 'platform_message.received' : 'message.received',
                    session_id: isPlatform ? 'platform' : String(sId),
                    restaurant_id: isPlatform ? null : sId,
                    from: cleanPhone,
                    sender_jid: senderJid,
                    sender_name: senderName,
                    text,
                    timestamp: msg.messageTimestamp,
                });

                if (hookRes && hookRes.auto_reply_text) {
                    try {
                        rememberGatewayOutbound(null, senderJid, cleanPhone, hookRes.auto_reply_text);
                        await sock.presenceSubscribe(senderJid).catch(() => {});
                        await sock.sendPresenceUpdate('composing', senderJid).catch(() => {});
                        const typingDelay = Math.floor(Math.random() * 1000) + 1500;
                        await new Promise((r) => setTimeout(r, typingDelay));
                        await sock.sendPresenceUpdate('paused', senderJid).catch(() => {});

                        const sent = await sock.sendMessage(senderJid, { text: hookRes.auto_reply_text });
                        rememberGatewayOutbound(sent?.key?.id, senderJid, cleanPhone, hookRes.auto_reply_text);
                        if (isPlatform) {
                            gatewayTelemetry.lastReplyAt = new Date().toISOString();
                        }
                        logger.info({ sessionId: sId, to: cleanPhone, msgId: sent?.key?.id }, 'Auto-reply dispatched successfully');
                    } catch (replyErr) {
                        logger.warn({ err: replyErr.message, sessionId: sId }, 'Failed to dispatch auto-reply');
                    }
                }
            }
        });

        return sessionData;
    })();

    startingPromises.set(sId, startPromise);
    try {
        return await startPromise;
    } finally {
        startingPromises.delete(sId);
    }
}

// Automatically resume existing paired sessions found on disk upon service startup
async function resumePersistedSessions() {
    const baseDir = path.join(__dirname, 'storage', 'sessions');
    if (!fs.existsSync(baseDir)) return;

    const entries = fs.readdirSync(baseDir, { withFileTypes: true });
    for (const entry of entries) {
        if (!entry.isDirectory()) continue;

        if (entry.name === 'platform' && hasStoredCreds('platform')) {
            logger.info('Found saved Platform Owner WhatsApp session, resuming...');
            startSession('platform').catch((err) => {
                logger.warn({ err: err.message }, 'Failed to resume Platform session');
            });
        } else if (entry.name.startsWith('restaurant_')) {
            const rId = parseInt(entry.name.replace('restaurant_', ''), 10);
            if (!isNaN(rId) && hasStoredCreds(rId)) {
                logger.info({ restaurantId: rId }, 'Found saved restaurant session, resuming...');
                startSession(rId).catch((err) => {
                    logger.warn({ err: err.message, restaurantId: rId }, 'Failed to resume saved session');
                });
            }
        }
    }
}

async function waitForConnectedSession(sId, maxWaitMs = 4500) {
    const start = Date.now();
    while (Date.now() - start < maxWaitMs) {
        const s = sessions.get(sId);
        if (s?.sock && s.status === 'connected') return s;
        if (!s || s.status === 'disconnected' || s.status === 'scan_qr') return s;
        await new Promise((r) => setTimeout(r, 250));
    }
    return sessions.get(sId);
}

// ---------------- Express App Setup ---------------- //

const app = express();
const allowedOrigins = process.env.CORS_ORIGIN
    ? process.env.CORS_ORIGIN.split(',').map((o) => o.trim()).filter(Boolean)
    : false;
app.use(cors({ origin: allowedOrigins }));
app.use(express.json({ limit: '10mb' }));

// Auth middleware for internal gateway calls
app.use((req, res, next) => {
    if (req.path === '/health') return next();

    const secret = req.headers['x-gateway-secret'];
    if (!secret || secret !== GATEWAY_SECRET) {
        return res.status(401).json({ success: false, message: 'Unauthorized gateway access' });
    }
    next();
});

// Health check endpoint (detailed session summary requires X-Gateway-Secret)
app.get('/health', (req, res) => {
    const secret = req.headers['x-gateway-secret'];
    if (!secret || secret !== GATEWAY_SECRET) {
        return res.json({
            success: true,
            service: 'tedallal-whatsapp-gateway',
            status: 'UP',
        });
    }

    const sessionSummaries = [];
    for (const [id, s] of sessions.entries()) {
        sessionSummaries.push({
            id: String(id),
            status: s.status,
            connected_at: s.connectedAt,
        });
    }
    res.json({
        success: true,
        service: 'tedallal-whatsapp-gateway',
        status: 'UP',
        active_sessions: sessions.size,
        connected_sessions: sessionSummaries.filter((s) => s.status === 'connected').length,
        sessions: sessionSummaries,
        telemetry: gatewayTelemetry,
        uptime_seconds: Math.floor(process.uptime()),
    });
});

// Get session status / QR (Supports numeric ID or 'platform')
app.get('/api/session/:id/status', async (req, res) => {
    const sId = normalizeSessionId(req.params.id);
    let session = sessions.get(sId);

    // Only auto-start if paired credentials (creds.json) actually exist on disk
    if (!session && hasStoredCreds(sId)) {
        session = await startSession(sId);
    }

    if (!session) {
        return res.json({
            success: true,
            status: 'disconnected',
            qr_code: null,
            phone: null,
            connected_at: null,
        });
    }

    res.json({
        success: true,
        status: session.status,
        qr_code: session.qr,
        phone: session.phone,
        connected_at: session.connectedAt,
        telemetry: isPlatformStatusRequest(sId) ? gatewayTelemetry : undefined,
    });
});

function isPlatformStatusRequest(sId) {
    return sId === 'platform';
}

// Verify whether a recipient phone number is registered on WhatsApp
app.post('/api/session/:id/check-number', async (req, res) => {
    const sId = normalizeSessionId(req.params.id);
    const digits = normalizeWhatsAppDigits(req.body?.phone);
    if (digits.length < 8 || digits.length > 15) {
        return res.status(422).json({ success: false, exists: false, message: 'Invalid phone number' });
    }

    let session = sessions.get(sId);
    if (!session && hasStoredCreds(sId)) {
        session = await startSession(sId);
    }
    if (session && session.status === 'connecting') {
        session = await waitForConnectedSession(sId, 4500);
    }
    if (!session?.sock || session.status !== 'connected') {
        return res.status(400).json({
            success: false,
            error_code: 'session_not_connected',
            message: `WhatsApp session (${sId}) is not connected`,
        });
    }

    try {
        const waResults = await Promise.race([
            session.sock.onWhatsApp(digits),
            new Promise((_, rej) => setTimeout(() => rej(new Error('onWhatsApp timeout')), 5000)),
        ]);
        const entry = Array.isArray(waResults) && waResults.length > 0 ? waResults[0] : null;
        return res.json({
            success: true,
            exists: entry ? entry.exists !== false : false,
            jid: entry?.jid || null,
            phone: digits,
        });
    } catch (err) {
        return res.status(503).json({
            success: false,
            error_code: 'lookup_failed',
            message: err?.message || 'WhatsApp lookup failed',
        });
    }
});

// Trigger human typing / presence simulation for a target recipient
app.post('/api/session/:id/presence', async (req, res) => {
    const sId = normalizeSessionId(req.params.id);
    const digits = normalizeWhatsAppDigits(req.body?.phone);
    const presence = ['composing', 'paused', 'available'].includes(req.body?.presence)
        ? req.body.presence
        : 'composing';
    const durationMs = Math.max(0, Math.min(5000, parseInt(req.body?.duration_ms || '0', 10) || 0));

    if (digits.length < 8 || digits.length > 15) {
        return res.status(422).json({ success: false, message: 'Invalid phone number' });
    }

    const session = sessions.get(sId);
    if (!session?.sock || session.status !== 'connected') {
        return res.status(400).json({
            success: false,
            error_code: 'session_not_connected',
            message: `WhatsApp session (${sId}) is not connected`,
        });
    }

    const targetJid = `${digits}@s.whatsapp.net`;
    try {
        await session.sock.presenceSubscribe(targetJid).catch(() => {});
        await session.sock.sendPresenceUpdate(presence, targetJid);
        if (presence === 'composing' && durationMs > 0) {
            await new Promise((r) => setTimeout(r, durationMs));
            await session.sock.sendPresenceUpdate('paused', targetJid).catch(() => {});
        }
        return res.json({ success: true, presence, duration_ms: durationMs });
    } catch (err) {
        return res.status(500).json({ success: false, message: err?.message || 'Presence update failed' });
    }
});

// Dispatch active probe + optional synchronized self-chat keep-alive heartbeat
app.post('/api/session/:id/heartbeat', async (req, res) => {
    const sId = normalizeSessionId(req.params.id);
    const sendSyncMessage = req.body?.send_sync_message !== false;

    try {
        const result = await dispatchSyncHeartbeat(sId, { sendSyncMessage });
        const statusCode = result.success ? 200 : 400;
        res.status(statusCode).json(result);
    } catch (err) {
        logger.error({ err: err?.message, sessionId: sId }, 'Session heartbeat dispatch failed');
        res.status(500).json({
            success: false,
            error_code: 'heartbeat_failed',
            message: err?.message || 'Failed to dispatch WhatsApp heartbeat',
        });
    }
});

// Start or request pairing QR code
app.post('/api/session/:id/start', async (req, res) => {
    const sId = normalizeSessionId(req.params.id);
    try {
        const session = await startSession(sId);
        res.json({
            success: true,
            status: session.status,
            qr_code: session.qr,
            phone: session.phone,
            connected_at: session.connectedAt,
        });
    } catch (err) {
        logger.error({ err, sessionId: sId }, 'Failed to start session');
        res.status(500).json({ success: false, message: err.message });
    }
});

// Disconnect / logout session
app.post('/api/session/:id/logout', async (req, res) => {
    const sId = normalizeSessionId(req.params.id);
    const session = sessions.get(sId);

    if (session?.keepAliveTimer) {
        clearInterval(session.keepAliveTimer);
        session.keepAliveTimer = null;
    }
    if (session?.reconnectTimer) {
        clearTimeout(session.reconnectTimer);
        session.reconnectTimer = null;
    }
    if (session) {
        session.superseded = true;
    }

    if (session?.sock) {
        try {
            await session.sock.logout();
        } catch (err) {
            logger.warn({ err: err.message, sessionId: sId }, 'Sock logout error, proceeding to clean files');
        }
    }

    cleanSessionDir(sId);
    sessions.delete(sId);

    const isPlatform = (sId === 'platform');
    await notifyLaravel({
        event: 'session.disconnected',
        session_id: isPlatform ? 'platform' : String(sId),
        restaurant_id: isPlatform ? null : sId,
    });

    res.json({
        success: true,
        message: 'Session disconnected and cleaned up successfully',
    });
});

// Send message to customer or prospective restaurant owner
app.post('/api/messages/send', async (req, res) => {
    const { restaurant_id, session_id, phone, text, simulate_typing } = req.body;

    const sId = normalizeSessionId(session_id || restaurant_id);
    let session = sessions.get(sId);

    // If creds exist on disk but not in memory yet, resume automatically
    if (!session && hasStoredCreds(sId)) {
        session = await startSession(sId);
    }

    // If reconnecting right after restart, wait up to 4.5s for socket open
    if (session && session.status === 'connecting') {
        session = await waitForConnectedSession(sId, 4500);
    }

    if (!session?.sock || session.status !== 'connected') {
        return res.status(400).json({
            success: false,
            error_code: 'session_not_connected',
            message: `WhatsApp session (${sId}) is not connected`,
        });
    }

    const digits = normalizeWhatsAppDigits(phone);
    if (digits.length < 8 || digits.length > 15) {
        return res.status(422).json({
            success: false,
            error_code: 'invalid_phone',
            message: 'رقم الهاتف المدخل غير صالح للإرسال عبر واتساب',
        });
    }

    // Verify registration on WhatsApp & resolve canonical JID (supports modern Multi-Device/LID accounts)
    let targetJid = `${digits}@s.whatsapp.net`;
    try {
        const lookupPromise = session.sock.onWhatsApp(digits);
        const timeoutPromise = new Promise((_, rej) => setTimeout(() => rej(new Error('onWhatsApp timeout')), 5000));
        const waResults = await Promise.race([lookupPromise, timeoutPromise]);

        if (Array.isArray(waResults) && waResults.length > 0) {
            if (waResults[0].exists === false) {
                logger.warn({ sessionId: sId, digits }, 'Recipient number is not registered on WhatsApp');
                return res.status(422).json({
                    success: false,
                    error_code: 'not_on_whatsapp',
                    message: 'رقم الهاتف المدخل غير مسجل على واتساب',
                });
            }
            if (waResults[0].jid) {
                targetJid = waResults[0].jid;
            }
        }
    } catch (lookupErr) {
        logger.debug({ err: lookupErr.message, sessionId: sId, digits }, 'onWhatsApp pre-check skipped, using default JID');
    }

    try {
        if (simulate_typing !== false) {
            await session.sock.presenceSubscribe(targetJid).catch(() => {});
            await session.sock.sendPresenceUpdate('composing', targetJid).catch(() => {});
            const typingDelay = Math.floor(Math.random() * 1200) + 1200; // 1.2s - 2.4s
            await new Promise((r) => setTimeout(r, typingDelay));
            await session.sock.sendPresenceUpdate('paused', targetJid).catch(() => {});
        }

        rememberGatewayOutbound(null, targetJid, digits, text);
        const sent = await session.sock.sendMessage(targetJid, { text });
        rememberGatewayOutbound(sent?.key?.id, targetJid, digits, text);

        logger.info({ sessionId: sId, to: digits, jid: targetJid, msgId: sent?.key?.id }, 'Message sent successfully');

        res.json({
            success: true,
            message_id: sent?.key?.id,
            to: digits,
        });
    } catch (err) {
        logger.error({ err: err.message, sessionId: sId, to: digits, jid: targetJid }, 'Failed to send message');
        res.status(500).json({
            success: false,
            error_code: 'send_failed',
            message: err.message || 'Failed to send WhatsApp message',
        });
    }
});

process.on('unhandledRejection', (err) => {
    logger.error({ err: err?.message || String(err) }, 'Unhandled promise rejection in WhatsApp gateway');
});

process.on('uncaughtException', (err) => {
    logger.error({ err: err?.message || String(err) }, 'Uncaught exception in WhatsApp gateway');
});

let isShuttingDown = false;
async function gracefulShutdown(signal) {
    if (isShuttingDown) return;
    isShuttingDown = true;
    logger.info({ signal }, 'Graceful shutdown initiated — preserving WhatsApp credentials and closing sockets');
    for (const [sId, sessionData] of sessions.entries()) {
        sessionData.superseded = true;
        if (sessionData.status === 'connected') {
            backupSessionCreds(sId);
        }
        teardownExistingSocket(sessionData);
    }
    await new Promise((r) => setTimeout(r, 250));
    process.exit(0);
}
process.on('SIGTERM', () => gracefulShutdown('SIGTERM'));
process.on('SIGINT', () => gracefulShutdown('SIGINT'));

app.listen(PORT, HOST, () => {
    logger.info({ port: PORT, host: HOST, webhook: LARAVEL_WEBHOOK_URL }, `Tedallal WhatsApp Gateway running on http://${HOST}:${PORT}`);
    resumePersistedSessions().catch((err) => {
        logger.error({ err }, 'Error during session persistence recovery');
    });
    setInterval(() => {
        const platform = sessions.get('platform');
        if (hasStoredCreds('platform') && (!platform || platform.status === 'disconnected')) {
            logger.info('Watchdog: recovering persisted Platform WhatsApp session...');
            startSession('platform', { preserveAttempts: true }).catch((err) => {
                logger.warn({ err: err?.message }, 'Watchdog failed to recover Platform session');
            });
        }
    }, 5 * 60 * 1000);
});
