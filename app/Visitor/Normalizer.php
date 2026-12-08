<?php

declare(strict_types=1);

namespace App\Visitor;

use App\Config;

/**
 * Whitelists and bounds client-supplied fields. Anything not listed here is
 * dropped, which prevents storage abuse and accidental PII collection.
 */
final class Normalizer
{
    /** @var array<string, int> field => max length */
    private const CLIENT_FIELDS = [
        'date_time' => 40,
        'time_zone' => 80,
        'language' => 80,
        'user_time' => 80,
        'battery' => 16,
        'charging' => 8,
        'orientation' => 40,
        'incognito' => 8,
        'ad_blocker' => 8,
        'screen_size' => 40,
        'colour_scheme' => 16,
        'hdr_screen' => 8,
        'gpu' => 200,
        'user_agent' => 512,
        'browser' => 120,
        'operating_system' => 80,
        'touch_screen' => 8,
        'platform' => 120,
        'referrer' => 512,
        'viewport' => 40,
        'pixel_ratio' => 16,
        'hardware_concurrency' => 8,
        'device_memory' => 16,
        'connection' => 40,
        'consent' => 8,
    ];

    /** @var array<string, string> */
    private const ALIASES = [
        'dateTime' => 'date_time',
        'timezone' => 'time_zone',
        'userTime' => 'user_time',
        'adBlocker' => 'ad_blocker',
        'screenSize' => 'screen_size',
        'colourScheme' => 'colour_scheme',
        'hdrScreen' => 'hdr_screen',
        'userAgent' => 'user_agent',
        'operatingSystem' => 'operating_system',
        'touchScreen' => 'touch_screen',
        'hardwareConcurrency' => 'hardware_concurrency',
        'deviceMemory' => 'device_memory',
        'pixelRatio' => 'pixel_ratio',
    ];

    /**
     * Passive hardware / display / capability signals that browsers expose.
     * This deliberately does not include active fingerprint hashes (canvas,
     * audio rendering), WebRTC local-IP discovery or font enumeration.
     *
     * @var array<string, int> field => max length
     */
    private const DEVICE_FIELDS = [
        // CPU, memory, storage, audio output
        'cpu_cores' => 8,
        'device_memory_gb' => 16,
        'max_touch_points' => 8,
        'js_heap_mb' => 16,
        'js_heap_limit_mb' => 16,
        'storage_quota_mb' => 24,
        'storage_usage_mb' => 24,
        'audio_sample_rate' => 16,
        'audio_channels' => 8,

        // GPU / WebGL / WebGPU
        'gpu_vendor' => 200,
        'gpu_renderer' => 200,
        'webgl_version' => 60,
        'webgl_vendor' => 200,
        'webgl_renderer' => 200,
        'webgl2_supported' => 8,
        'webgl_extensions' => 512,
        'webgl_extensions_count' => 8,
        'webgl_max_texture_size' => 12,
        'webgl_max_viewport' => 24,
        'webgl_max_renderbuffer_size' => 12,
        'webgl_max_vertex_attribs' => 8,
        'webgl_max_texture_units' => 8,
        'webgl_max_combined_texture_units' => 8,
        'webgpu_vendor' => 120,
        'webgpu_architecture' => 120,
        'webgpu_device' => 120,
        'webgpu_description' => 200,
        'webgpu_fallback' => 8,

        // User-Agent client hints / platform
        'ua_brands' => 300,
        'ua_full_version' => 120,
        'ua_full_version_list' => 300,
        'ua_platform' => 60,
        'ua_platform_version' => 60,
        'ua_architecture' => 40,
        'ua_bitness' => 16,
        'ua_model' => 80,
        'ua_mobile' => 8,
        'ua_wow64' => 8,
        'vendor' => 80,
        'product' => 40,
        'app_name' => 40,
        'app_version' => 200,
        'app_code_name' => 40,
        'oscpu' => 200,
        'build_id' => 40,
        'webdriver' => 8,
        'pdf_viewer' => 8,
        'plugins' => 512,
        'mime_types_count' => 8,
        'language_list' => 200,

        // Display and media queries
        'screen_width' => 8,
        'screen_height' => 8,
        'screen_avail_width' => 8,
        'screen_avail_height' => 8,
        'screen_avail_left' => 8,
        'screen_avail_top' => 8,
        'screen_color_depth' => 8,
        'screen_pixel_depth' => 8,
        'screen_is_extended' => 8,
        'orientation_angle' => 8,
        'window_outer_width' => 8,
        'window_outer_height' => 8,
        'window_screen_x' => 8,
        'window_screen_y' => 8,
        'viewport_scale' => 16,
        'refresh_rate_hz' => 16,
        'colour_gamut' => 40,
        'dynamic_range' => 40,
        'forced_colors' => 40,
        'inverted_colors' => 40,
        'monochrome' => 40,
        'prefers_reduced_motion' => 8,
        'prefers_contrast' => 40,
        'pointer' => 40,
        'hover' => 40,
        'any_pointer_coarse' => 8,
        'any_hover' => 40,

        // Locale / Intl
        'locale' => 80,
        'calendar' => 40,
        'numbering_system' => 40,
        'hour_cycle' => 20,
        'collation' => 40,
        'time_zone_offset' => 12,

        // Network, privacy, document
        'connection_rtt' => 12,
        'connection_downlink' => 16,
        'connection_save_data' => 8,
        'online' => 8,
        'do_not_track' => 20,
        'global_privacy_control' => 8,
        'cookie_enabled' => 8,
        'character_set' => 40,
        'compat_mode' => 20,
        'content_type' => 60,
        'visibility_state' => 20,
        'has_focus' => 8,
        'document_referrer' => 512,

        // API availability and device counts
        'api_bluetooth' => 8,
        'api_usb' => 8,
        'api_serial' => 8,
        'api_hid' => 8,
        'api_share' => 8,
        'api_clipboard' => 8,
        'api_geolocation' => 8,
        'api_service_worker' => 8,
        'api_notifications' => 8,
        'media_audio_inputs' => 8,
        'media_audio_outputs' => 8,
        'media_video_inputs' => 8,
    ];

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public function sanitizeClient(array $input): array
    {
        return $this->sanitizeFields($input, self::CLIENT_FIELDS, self::ALIASES);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public function sanitizeDevice(array $input): array
    {
        return $this->sanitizeFields($input, self::DEVICE_FIELDS);
    }

    /**
     * @param array<string, string> $client
     * @param array<string, mixed>  $server
     * @param array<string, string> $device
     * @return array<string, mixed>
     */
    public function buildRecord(array $client, array $server, array $device = []): array
    {
        return [
            'schema' => 2,
            'id' => (string) ($server['request_id'] ?? ''),
            'received_at' => gmdate('c'),
            'client' => $client,
            'device' => $device,
            'server' => $server,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, int>   $fields
     * @param array<string, string> $aliases
     * @return array<string, string>
     */
    private function sanitizeFields(array $input, array $fields, array $aliases = []): array
    {
        $out = [];

        foreach ($input as $key => $value) {
            if (!is_string($key)) {
                continue;
            }

            $key = $aliases[$key] ?? $key;

            if (!array_key_exists($key, $fields) || !is_scalar($value)) {
                continue;
            }

            $string = preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $value) ?? (string) $value;
            $string = trim($string);

            if ($string === '') {
                continue;
            }

            $out[$key] = mb_substr($string, 0, $fields[$key], 'UTF-8');
        }

        return $out;
    }
}
