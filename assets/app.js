(() => {
    'use strict';

    const root = document.getElementById('wait');
    if (!root) {
        return;
    }

    const endpoint = root.dataset.logEndpoint || 'log_user_info.php';
    const redirectUrl = root.dataset.redirect || '/';
    const requireConsent = root.dataset.requireConsent === '1';
    // Default to on so a stale template cannot silently disable collection.
    const collectDevice = root.dataset.collectDevice !== '0';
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

    const numberOrUnknown = (value) => (
        typeof value === 'number' && Number.isFinite(value) ? String(value) : 'Unknown'
    );

    function getHardwareInfo() {
        const out = {
            cpu_cores: navigator.hardwareConcurrency ? String(navigator.hardwareConcurrency) : 'Unknown',
            device_memory_gb: navigator.deviceMemory ? String(navigator.deviceMemory) : 'Unknown',
            max_touch_points: typeof navigator.maxTouchPoints === 'number' ? String(navigator.maxTouchPoints) : 'Unknown',
            vendor: navigator.vendor || 'Unknown',
            product: navigator.product || 'Unknown',
            app_name: navigator.appName || 'Unknown',
            app_version: navigator.appVersion || 'Unknown',
            app_code_name: navigator.appCodeName || 'Unknown',
            oscpu: navigator.oscpu || 'Unknown',
            build_id: navigator.buildID || 'Unknown',
            webdriver: navigator.webdriver ? 'Yes' : 'No',
            pdf_viewer: typeof navigator.pdfViewerEnabled === 'boolean'
                ? (navigator.pdfViewerEnabled ? 'Yes' : 'No')
                : 'Unknown',
            language_list: (navigator.languages || []).join(', '),
            do_not_track: navigator.doNotTrack || window.doNotTrack || 'Unknown',
            global_privacy_control: navigator.globalPrivacyControl ? 'Yes' : 'No',
            cookie_enabled: navigator.cookieEnabled ? 'Yes' : 'No',
            online: navigator.onLine ? 'Yes' : 'No',
        };

        try {
            out.plugins = Array.from(navigator.plugins || [])
                .map((plugin) => plugin.name)
                .filter(Boolean)
                .join(', ')
                .slice(0, 512);
            out.mime_types_count = String((navigator.mimeTypes || []).length);
        } catch (error) {
            // Legacy plugin API unavailable.
        }

        const memory = window.performance && window.performance.memory;
        if (memory) {
            if (memory.usedJSHeapSize) {
                out.js_heap_mb = String(Math.round(memory.usedJSHeapSize / 1048576));
            }
            if (memory.jsHeapSizeLimit) {
                out.js_heap_limit_mb = String(Math.round(memory.jsHeapSizeLimit / 1048576));
            }
        }

        try {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (AudioContextClass) {
                const context = new AudioContextClass();
                out.audio_sample_rate = String(context.sampleRate);
                try {
                    if (typeof context.destination.maxChannelCount === 'number') {
                        out.audio_channels = String(context.destination.maxChannelCount);
                    }
                } catch (error) {
                    // maxChannelCount is not exposed everywhere.
                }
                if (typeof context.close === 'function') {
                    context.close().catch(() => {});
                }
            }
        } catch (error) {
            // AudioContext may be blocked by autoplay policy.
        }

        return out;
    }

    function getWebGLInfo() {
        const out = {};

        try {
            const canvas = document.createElement('canvas');
            const gl = canvas.getContext('webgl') || canvas.getContext('experimental-webgl');

            // A canvas can only hold one context type, so probe WebGL2 separately.
            const webgl2 = document.createElement('canvas').getContext('webgl2');
            out.webgl2_supported = webgl2 ? 'Yes' : 'No';

            if (!gl) {
                out.webgl_version = 'Unavailable';
                return out;
            }

            const debug = gl.getExtension('WEBGL_debug_renderer_info');
            const vendor = debug ? gl.getParameter(debug.UNMASKED_VENDOR_WEBGL) : gl.getParameter(gl.VENDOR);
            const renderer = debug ? gl.getParameter(debug.UNMASKED_RENDERER_WEBGL) : gl.getParameter(gl.RENDERER);

            out.webgl_vendor = String(vendor || 'Unknown');
            out.webgl_renderer = String(renderer || 'Unknown');
            out.gpu_vendor = out.webgl_vendor;
            out.gpu_renderer = out.webgl_renderer;
            out.webgl_version = String(gl.getParameter(gl.VERSION) || 'Unknown');

            const extensions = gl.getSupportedExtensions() || [];
            out.webgl_extensions_count = String(extensions.length);
            out.webgl_extensions = extensions.join(', ').slice(0, 512);

            const viewport = gl.getParameter(gl.MAX_VIEWPORT_DIMS);
            if (viewport && viewport.length >= 2) {
                out.webgl_max_viewport = `${viewport[0]} x ${viewport[1]}`;
            }

            out.webgl_max_texture_size = String(gl.getParameter(gl.MAX_TEXTURE_SIZE));
            out.webgl_max_renderbuffer_size = String(gl.getParameter(gl.MAX_RENDERBUFFER_SIZE));
            out.webgl_max_vertex_attribs = String(gl.getParameter(gl.MAX_VERTEX_ATTRIBS));
            out.webgl_max_texture_units = String(gl.getParameter(gl.MAX_TEXTURE_IMAGE_UNITS));
            out.webgl_max_combined_texture_units = String(gl.getParameter(gl.MAX_COMBINED_TEXTURE_IMAGE_UNITS));
        } catch (error) {
            // WebGL unavailable.
        }

        return out;
    }

    async function getWebGPUInfo() {
        const out = {};

        try {
            if (!navigator.gpu || typeof navigator.gpu.requestAdapter !== 'function') {
                return { webgpu_vendor: 'Unsupported' };
            }

            const adapter = await navigator.gpu.requestAdapter();
            if (!adapter) {
                return { webgpu_vendor: 'No adapter' };
            }

            let info = adapter.info;
            if (!info && typeof adapter.requestAdapterInfo === 'function') {
                info = await adapter.requestAdapterInfo();
            }

            if (info) {
                out.webgpu_vendor = info.vendor || '';
                out.webgpu_architecture = info.architecture || '';
                out.webgpu_device = info.device || '';
                out.webgpu_description = info.description || '';
            }

            out.webgpu_fallback = adapter.isFallbackAdapter ? 'Yes' : 'No';
        } catch (error) {
            // WebGPU unavailable or blocked.
        }

        return out;
    }

    async function getUAData() {
        const out = {};

        try {
            const uaData = navigator.userAgentData;
            if (!uaData) {
                return out;
            }

            out.ua_brands = (uaData.brands || []).map((brand) => `${brand.brand} ${brand.version}`).join(', ');
            out.ua_mobile = uaData.mobile ? 'Yes' : 'No';

            if (typeof uaData.getHighEntropyValues === 'function') {
                const values = await uaData.getHighEntropyValues([
                    'platform', 'platformVersion', 'architecture', 'bitness',
                    'model', 'uaFullVersion', 'fullVersionList', 'wow64',
                ]);

                out.ua_platform = values.platform || '';
                out.ua_platform_version = values.platformVersion || '';
                out.ua_architecture = values.architecture || '';
                out.ua_bitness = values.bitness || '';
                out.ua_model = values.model || '';
                out.ua_full_version = values.uaFullVersion || '';
                out.ua_full_version_list = (values.fullVersionList || [])
                    .map((brand) => `${brand.brand} ${brand.version}`)
                    .join(', ');
                out.ua_wow64 = values.wow64 ? 'Yes' : 'No';
            }
        } catch (error) {
            // Client hints unavailable.
        }

        return out;
    }

    function getScreenInfo() {
        const screenInfo = window.screen || {};
        const viewport = window.visualViewport;

        return {
            screen_width: numberOrUnknown(screenInfo.width),
            screen_height: numberOrUnknown(screenInfo.height),
            screen_avail_width: numberOrUnknown(screenInfo.availWidth),
            screen_avail_height: numberOrUnknown(screenInfo.availHeight),
            screen_avail_left: numberOrUnknown(screenInfo.availLeft),
            screen_avail_top: numberOrUnknown(screenInfo.availTop),
            screen_color_depth: numberOrUnknown(screenInfo.colorDepth),
            screen_pixel_depth: numberOrUnknown(screenInfo.pixelDepth),
            screen_is_extended: typeof screenInfo.isExtended === 'boolean'
                ? (screenInfo.isExtended ? 'Yes' : 'No')
                : 'Unknown',
            orientation_angle: screenInfo.orientation && typeof screenInfo.orientation.angle === 'number'
                ? String(screenInfo.orientation.angle)
                : 'Unknown',
            window_outer_width: numberOrUnknown(window.outerWidth),
            window_outer_height: numberOrUnknown(window.outerHeight),
            window_screen_x: numberOrUnknown(window.screenX),
            window_screen_y: numberOrUnknown(window.screenY),
            viewport_scale: viewport ? numberOrUnknown(viewport.scale) : 'Unknown',
        };
    }

    function getMatchMediaInfo() {
        if (!window.matchMedia) {
            return {};
        }

        const matches = (query) => {
            try {
                return window.matchMedia(query).matches;
            } catch (error) {
                return false;
            }
        };

        return {
            prefers_reduced_motion: matches('(prefers-reduced-motion: reduce)') ? 'Yes' : 'No',
            prefers_contrast: matches('(prefers-contrast: more)')
                ? 'More'
                : (matches('(prefers-contrast: less)') ? 'Less' : 'No preference'),
            forced_colors: matches('(forced-colors: active)') ? 'Active' : 'None',
            inverted_colors: matches('(inverted-colors: inverted)') ? 'Inverted' : 'None',
            monochrome: matches('(monochrome)') ? 'Yes' : 'No',
            colour_gamut: matches('(color-gamut: rec2020)')
                ? 'rec2020'
                : (matches('(color-gamut: p3)') ? 'p3' : (matches('(color-gamut: srgb)') ? 'srgb' : 'Unknown')),
            dynamic_range: matches('(dynamic-range: high)') ? 'High' : 'Standard',
            pointer: matches('(pointer: fine)') ? 'Fine' : (matches('(pointer: coarse)') ? 'Coarse' : 'None'),
            hover: matches('(hover: hover)') ? 'Hover' : 'None',
            any_pointer_coarse: matches('(any-pointer: coarse)') ? 'Yes' : 'No',
            any_hover: matches('(any-hover: hover)') ? 'Hover' : 'None',
        };
    }

    function getIntlInfo() {
        try {
            const options = Intl.DateTimeFormat().resolvedOptions();

            return {
                locale: options.locale || '',
                calendar: options.calendar || '',
                numbering_system: options.numberingSystem || '',
                hour_cycle: options.hourCycle || '',
                collation: options.collation || '',
                time_zone_offset: String(new Date().getTimezoneOffset()),
            };
        } catch (error) {
            return {};
        }
    }

    function getNetworkInfo() {
        const connection = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
        if (!connection) {
            return { connection_type: 'Unknown' };
        }

        return {
            connection_type: connection.effectiveType || 'Unknown',
            connection_rtt: numberOrUnknown(connection.rtt),
            connection_downlink: numberOrUnknown(connection.downlink),
            connection_save_data: connection.saveData ? 'Yes' : 'No',
        };
    }

    function getDocumentInfo() {
        return {
            character_set: document.characterSet || 'Unknown',
            compat_mode: document.compatMode || 'Unknown',
            content_type: document.contentType || 'Unknown',
            visibility_state: document.visibilityState || 'Unknown',
            has_focus: document.hasFocus() ? 'Yes' : 'No',
            document_referrer: document.referrer ? document.referrer.slice(0, 200) : 'none',
        };
    }

    function getApiSupport() {
        const yesNo = (value) => (value ? 'Yes' : 'No');

        return {
            api_bluetooth: yesNo('bluetooth' in navigator),
            api_usb: yesNo('usb' in navigator),
            api_serial: yesNo('serial' in navigator),
            api_hid: yesNo('hid' in navigator),
            api_share: yesNo(typeof navigator.share === 'function'),
            api_clipboard: yesNo(!!navigator.clipboard),
            api_geolocation: yesNo('geolocation' in navigator),
            api_service_worker: yesNo('serviceWorker' in navigator),
            api_notifications: yesNo('Notification' in window),
        };
    }

    async function getMediaDeviceCounts() {
        try {
            if (!navigator.mediaDevices || typeof navigator.mediaDevices.enumerateDevices !== 'function') {
                return {};
            }

            const devices = await navigator.mediaDevices.enumerateDevices();
            const counts = { audioinput: 0, audiooutput: 0, videoinput: 0 };

            for (const device of devices) {
                if (counts[device.kind] !== undefined) {
                    counts[device.kind]++;
                }
            }

            return {
                media_audio_inputs: String(counts.audioinput),
                media_audio_outputs: String(counts.audiooutput),
                media_video_inputs: String(counts.videoinput),
            };
        } catch (error) {
            return {};
        }
    }

    async function getStorageInfo() {
        try {
            if (!navigator.storage || typeof navigator.storage.estimate !== 'function') {
                return {};
            }

            const estimate = await navigator.storage.estimate();

            return {
                storage_quota_mb: String(Math.round((estimate.quota || 0) / 1048576)),
                storage_usage_mb: String(Math.round((estimate.usage || 0) / 1048576)),
            };
        } catch (error) {
            return {};
        }
    }

    function measureRefreshRate(duration = 250) {
        return new Promise((resolve) => {
            if (typeof window.requestAnimationFrame !== 'function') {
                resolve('Unknown');
                return;
            }

            let frames = 0;
            const start = performance.now();
            const stop = start + duration;

            const tick = (now) => {
                frames++;
                if (now >= stop) {
                    const elapsed = now - start;
                    resolve(elapsed > 0 ? String(Math.round((frames / elapsed) * 1000)) : 'Unknown');
                    return;
                }
                window.requestAnimationFrame(tick);
            };

            window.requestAnimationFrame(tick);
        });
    }

    async function collectDeviceInfo() {
        const [uaData, webGpu, mediaDevices, storage, refreshRate] = await Promise.all([
            withTimeout(getUAData(), 900, {}),
            withTimeout(getWebGPUInfo(), 900, {}),
            withTimeout(getMediaDeviceCounts(), 900, {}),
            withTimeout(getStorageInfo(), 900, {}),
            withTimeout(measureRefreshRate(), 600, 'Unknown'),
        ]);

        const device = Object.assign(
            {},
            getHardwareInfo(),
            getWebGLInfo(),
            uaData,
            webGpu,
            getScreenInfo(),
            getMatchMediaInfo(),
            getIntlInfo(),
            getNetworkInfo(),
            getDocumentInfo(),
            getApiSupport(),
            mediaDevices,
            storage,
            { refresh_rate_hz: String(refreshRate) },
        );

        // Drop empty values so the payload stays compact.
        return Object.fromEntries(
            Object.entries(device).filter(([, value]) => value !== '' && value !== null && value !== undefined),
        );
    }

    async function collect() {
        const devicePromise = collectDevice ? collectDeviceInfo() : Promise.resolve(null);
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

        const [battery, incognito, adBlocker, device] = await Promise.all([
            getBattery(),
            detectIncognito(),
            detectAdBlocker(),
            devicePromise,
        ]);

        data.battery = battery.level;
        data.charging = battery.charging;
        data.incognito = incognito;
        data.ad_blocker = adBlocker;

        if (device) {
            data.device = device;
        }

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
