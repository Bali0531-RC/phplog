(() => {
    'use strict';

    const root = document.getElementById('wait');
    if (!root) {
        return;
    }

    const endpoint = root.dataset.logEndpoint || 'log_user_info.php';
    const redirectUrl = root.dataset.redirect || '/';
    const requireConsent = root.dataset.requireConsent === '1';
    const statusEl = document.getElementById('status');
    const button = document.getElementById('consent-button');

    const setStatus = (text) => {
        if (statusEl) {
            statusEl.textContent = text;
        }
    };

    /** Resolve with a fallback if a third-party/optional API stalls. */
    const withTimeout = (promise, ms, fallback) => Promise.race([
        promise.catch(() => fallback),
        new Promise((resolve) => setTimeout(() => resolve(fallback), ms)),
    ]);

    function getBrowserInfo() {
        const ua = navigator.userAgent || '';
        const tests = [
            [/Edg\/(\d+)/, 'Microsoft Edge'],
            [/OPR\/(\d+)/, 'Opera'],
            [/Firefox\/(\d+)/, 'Firefox'],
            [/Chrome\/(\d+)/, 'Chrome'],
            [/Version\/(\d+).+Safari/, 'Safari'],
            [/Safari\/(\d+)/, 'Safari'],
        ];

        for (const [pattern, label] of tests) {
            const match = ua.match(pattern);
            if (match) {
                return `${label} ${match[1]}`;
            }
        }

        return 'Unknown';
    }

    function getOSInfo() {
        const ua = navigator.userAgent || '';

        if (/Windows NT 10/.test(ua)) return 'Windows 10/11';
        if (/Windows/.test(ua)) return 'Windows';
        if (/Android/.test(ua)) return 'Android';
        if (/iPhone|iPad|iPod/.test(ua)) return 'iOS';
        if (/Mac OS X/.test(ua)) return 'macOS';
        if (/CrOS/.test(ua)) return 'ChromeOS';
        if (/Linux/.test(ua)) return 'Linux';

        return navigator.platform || 'Unknown';
    }

    function getGpu() {
        try {
            const canvas = document.createElement('canvas');
            const gl = canvas.getContext('webgl') || canvas.getContext('experimental-webgl');
            if (!gl) {
                return 'Unavailable';
            }

            const debug = gl.getExtension('WEBGL_debug_renderer_info');
            if (!debug) {
                return 'Unknown';
            }

            const vendor = gl.getParameter(debug.UNMASKED_VENDOR_WEBGL) || '';
            const renderer = gl.getParameter(debug.UNMASKED_RENDERER_WEBGL) || '';

            return `${vendor}, ${renderer}`.replace(/^,\s*/, '').trim() || 'Unknown';
        } catch (error) {
            return 'Unknown';
        }
    }

    function detectAdBlocker() {
        return withTimeout(new Promise((resolve) => {
            try {
                const probe = document.createElement('div');
                probe.className = 'adsbox ad-banner ad-probe';
                probe.innerHTML = '&nbsp;';
                document.body.appendChild(probe);

                window.setTimeout(() => {
                    const blocked = probe.offsetHeight === 0 || probe.offsetParent === null;
                    probe.remove();
                    resolve(blocked ? 'Yes' : 'No');
                }, 120);
            } catch (error) {
                resolve('Unknown');
            }
        }), 400, 'Unknown');
    }

    function detectIncognito() {
        return withTimeout(new Promise((resolve) => {
            const fs = window.RequestFileSystem || window.webkitRequestFileSystem;
            if (!fs) {
                resolve('Unknown');
                return;
            }

            try {
                fs(window.TEMPORARY, 100, () => resolve('No'), () => resolve('Yes'));
            } catch (error) {
                resolve('Unknown');
            }
        }), 400, 'Unknown');
    }

    function getBattery() {
        return withTimeout((async () => {
            if (!navigator.getBattery) {
                return { level: 'Unknown', charging: 'Unknown' };
            }

            const battery = await navigator.getBattery();

            return {
                level: `${Math.round(battery.level * 100)}%`,
                charging: battery.charging ? 'Yes' : 'No',
            };
        })(), 500, { level: 'Unknown', charging: 'Unknown' });
    }

    function getReferrer() {
        try {
            const ref = (new URLSearchParams(window.location.search).get('ref') || '').trim();

            if (!ref) {
                return 'none';
            }

            // Re-add the original <@id> pattern for numeric Discord IDs.
            // The server renders it without pinging (allowed_mentions.parse = []).
            if (/^\d{1,25}$/.test(ref)) {
                return `<@${ref}>`;
            }

            return ref.slice(0, 200);
        } catch (error) {
            return 'none';
        }
    }

    async function collect() {
        const data = {
            date_time: new Date().toISOString(),
            user_time: new Date().toString(),
            time_zone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'Unknown',
            language: navigator.language || 'Unknown',
            user_agent: navigator.userAgent || 'Unknown',
            platform: navigator.platform || 'Unknown',
            browser: getBrowserInfo(),
            operating_system: getOSInfo(),
            touch_screen: ('ontouchstart' in window) ? 'Yes' : 'No',
            orientation: (screen.orientation && screen.orientation.type) || 'Unknown',
            screen_size: `${screen.width} x ${screen.height}`,
            viewport: `${window.innerWidth} x ${window.innerHeight}`,
            pixel_ratio: String(window.devicePixelRatio || 1),
            colour_scheme: (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches)
                ? 'Dark'
                : 'Light',
            hdr_screen: (screen.colorDepth > 24) ? 'Yes' : 'No',
            hardware_concurrency: navigator.hardwareConcurrency
                ? String(navigator.hardwareConcurrency)
                : 'Unknown',
            device_memory: navigator.deviceMemory ? String(navigator.deviceMemory) : 'Unknown',
            connection: (navigator.connection && navigator.connection.effectiveType) || 'Unknown',
            gpu: getGpu(),
            referrer: getReferrer(),
        };

        const [battery, incognito, adBlocker] = await Promise.all([
            getBattery(),
            detectIncognito(),
            detectAdBlocker(),
        ]);

        data.battery = battery.level;
        data.charging = battery.charging;
        data.incognito = incognito;
        data.ad_blocker = adBlocker;

        return data;
    }

    async function send(payload) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 5000);

        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
                credentials: 'same-origin',
                signal: controller.signal,
                keepalive: true,
            });

            return response.ok;
        } catch (error) {
            try {
                const blob = new Blob([JSON.stringify(payload)], { type: 'application/json' });
                navigator.sendBeacon(endpoint, blob);
            } catch (ignored) {
                // Best effort only.
            }

            return false;
        } finally {
            clearTimeout(timer);
        }
    }

    function go() {
        try {
            window.location.replace(redirectUrl || '/');
        } catch (error) {
            window.location.href = redirectUrl || '/';
        }
    }

    async function run(consent) {
        setStatus('Collecting details…');

        try {
            const data = await collect();
            data.consent = consent ? 'yes' : 'no';
            await send(data);
        } catch (error) {
            // Never trap the visitor because logging failed.
            console.warn('phplog: collection failed', error);
        }

        go();
    }

    if (requireConsent) {
        if (button) {
            button.addEventListener('click', () => {
                button.disabled = true;
                setStatus('Collecting details…');
                run(true);
            }, { once: true });
        }
    } else {
        const start = () => run(false);

        if (document.readyState === 'complete') {
            start();
        } else {
            window.addEventListener('load', start, { once: true });
        }
    }
})();
