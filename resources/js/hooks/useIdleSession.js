import { useState, useEffect, useRef, useCallback } from 'react';

const LAST_ACTIVITY_KEY = 'sipd_last_activity';
const FORCE_LOGOUT_KEY = 'sipd_force_logout';
const CHANNEL_NAME = 'sipd_session_channel';
const ACTIVITY_THROTTLE_MS = 1000;
const WARNING_WINDOW_SECONDS = 120; // 2 minutes before expiry

export default function useIdleSession({
  enabled,
  timeoutSeconds = 3600,
  onTimeout,
  onRemoteLogout,
}) {
  const [warningOpen, setWarningOpen] = useState(false);
  const [remainingSeconds, setRemainingSeconds] = useState(WARNING_WINDOW_SECONDS);
  const [extending, setExtending] = useState(false);

  const lastActivityRef = useRef(Date.now());
  const lastThrottleRef = useRef(0);
  const lastServerPingRef = useRef(Date.now());
  const timedOutRef = useRef(false);
  const warningOpenRef = useRef(false);
  const channelRef = useRef(null);

  useEffect(() => {
    warningOpenRef.current = warningOpen;
  }, [warningOpen]);

  const writeActivity = useCallback((timestamp) => {
    lastActivityRef.current = timestamp;
    try {
      localStorage.setItem(LAST_ACTIVITY_KEY, String(timestamp));
    } catch {}
    try {
      channelRef.current?.postMessage({ type: 'activity', timestamp });
    } catch {}
  }, []);

  const broadcastLogout = useCallback((reason) => {
    const payload = { timestamp: Date.now(), reason };
    try {
      localStorage.setItem(FORCE_LOGOUT_KEY, JSON.stringify(payload));
    } catch {}
    try {
      channelRef.current?.postMessage({ type: 'logout', reason });
    } catch {}
  }, []);

  const extendSession = useCallback(async () => {
    setExtending(true);
    try {
      const res = await fetch('/api/session/ping', {
        method: 'POST',
        headers: { Accept: 'application/json' },
      });
      if (res.status === 401) {
        timedOutRef.current = true;
        setWarningOpen(false);
        onTimeout?.('expired');
        return;
      }
      const now = Date.now();
      lastServerPingRef.current = now;
      timedOutRef.current = false;
      writeActivity(now);
      setWarningOpen(false);
    } catch {
      // Keep local timer reset only if server couldn't be reached temporarily
      writeActivity(Date.now());
      setWarningOpen(false);
    } finally {
      setExtending(false);
    }
  }, [onTimeout, writeActivity]);

  useEffect(() => {
    if (!enabled) {
      setWarningOpen(false);
      timedOutRef.current = false;
      return;
    }

    const now = Date.now();
    timedOutRef.current = false;
    lastServerPingRef.current = now;
    writeActivity(now);

    try {
      if (typeof BroadcastChannel !== 'undefined') {
        channelRef.current = new BroadcastChannel(CHANNEL_NAME);
        channelRef.current.onmessage = (event) => {
          const msg = event?.data;
          if (!msg) return;
          if (msg.type === 'activity' && typeof msg.timestamp === 'number') {
            lastActivityRef.current = Math.max(lastActivityRef.current, msg.timestamp);
            setWarningOpen(false);
          } else if (msg.type === 'logout') {
            timedOutRef.current = true;
            setWarningOpen(false);
            onRemoteLogout?.(msg.reason || 'manual');
          }
        };
      }
    } catch {}

    const handleUserActivity = () => {
      // Once the warning modal is visible, require an explicit button click
      if (warningOpenRef.current || timedOutRef.current) return;

      const current = Date.now();
      if (current - lastThrottleRef.current < ACTIVITY_THROTTLE_MS) return;
      lastThrottleRef.current = current;
      writeActivity(current);

      // Keep server session alive during active client-side interaction (at most every 5 min)
      if (current - lastServerPingRef.current >= 5 * 60 * 1000) {
        lastServerPingRef.current = current;
        fetch('/api/session/ping', {
          method: 'POST',
          headers: { Accept: 'application/json' },
        }).catch(() => {});
      }
    };

    const handleStorage = (e) => {
      if (e.key === LAST_ACTIVITY_KEY && e.newValue) {
        const ts = Number(e.newValue);
        if (!Number.isNaN(ts)) {
          lastActivityRef.current = Math.max(lastActivityRef.current, ts);
          setWarningOpen(false);
        }
      } else if (e.key === FORCE_LOGOUT_KEY && e.newValue) {
        try {
          const parsed = JSON.parse(e.newValue);
          timedOutRef.current = true;
          setWarningOpen(false);
          onRemoteLogout?.(parsed?.reason || 'manual');
        } catch {}
      }
    };

    const events = ['mousemove', 'mousedown', 'keydown', 'scroll', 'touchstart'];
    events.forEach((evt) => window.addEventListener(evt, handleUserActivity, { passive: true }));
    window.addEventListener('storage', handleStorage);

    const effectiveWarningSeconds = Math.min(WARNING_WINDOW_SECONDS, Math.floor(timeoutSeconds / 2));

    const interval = window.setInterval(() => {
      if (timedOutRef.current) return;

      let latest = lastActivityRef.current;
      try {
        const stored = Number(localStorage.getItem(LAST_ACTIVITY_KEY));
        if (!Number.isNaN(stored) && stored > latest) {
          latest = stored;
          lastActivityRef.current = stored;
        }
      } catch {}

      const elapsedSeconds = Math.floor((Date.now() - latest) / 1000);
      const left = timeoutSeconds - elapsedSeconds;

      if (left <= 0) {
        timedOutRef.current = true;
        setWarningOpen(false);
        broadcastLogout('expired');
        onTimeout?.('expired');
        return;
      }

      if (left <= effectiveWarningSeconds) {
        setWarningOpen(true);
        setRemainingSeconds(left);
      } else if (warningOpenRef.current) {
        setWarningOpen(false);
      }
    }, 1000);

    return () => {
      events.forEach((evt) => window.removeEventListener(evt, handleUserActivity));
      window.removeEventListener('storage', handleStorage);
      window.clearInterval(interval);
      try {
        channelRef.current?.close();
        channelRef.current = null;
      } catch {}
    };
  }, [enabled, timeoutSeconds, writeActivity, broadcastLogout, onTimeout, onRemoteLogout]);

  return {
    warningOpen,
    remainingSeconds,
    extending,
    extendSession,
    broadcastLogout,
  };
}
