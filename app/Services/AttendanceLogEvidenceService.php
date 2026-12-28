<?php

namespace App\Services;

use App\Models\FingerspotAttendanceLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceLogEvidenceService
{
    public function __construct(
        private readonly HrAttendanceReportService $attendanceReportService
    ) {}

    public function locationDetail(FingerspotAttendanceLog $log): array
    {
        $log->loadMissing('karyawan');

        $meta = $this->attendanceReportService->scanMeta($log) ?? [];
        $photoLocation = $this->resolveSelfiePhotoFile($log);

        $geocode = [
            'status' => 'no_coordinates',
            'full_address' => $meta['location_address'] ?? null,
            'short_address' => $meta['location_address'] ?? null,
            'address_components' => null,
        ];

        if (($meta['has_location'] ?? false) === true) {
            if (! empty($meta['location_address'])) {
                $geocode['status'] = 'resolved';
            } else {
                $geocode = $this->reverseGeocode(
                    (float) $meta['latitude'],
                    (float) $meta['longitude']
                );
            }
        }

        $employee = $log->karyawan;
        $department = $employee ? ($employee->departement ?: ($employee->divisi ?: 'Tanpa Departemen')) : null;

        return [
            'log_id' => $log->id,
            'pin' => $log->pin,
            'employee' => $employee ? [
                'nik' => $employee->nik,
                'name' => $employee->nama_karyawan,
                'position' => $employee->jabatan ?: ($employee->posisi ?: '-'),
                'department' => $department,
            ] : null,
            'scan_date' => $log->scan_date?->format('Y-m-d H:i:s'),
            'date' => $log->scan_date?->toDateString(),
            'scan_time' => $log->scan_date?->format('H:i:s'),
            'status_scan' => $log->status_scan,
            'source' => $meta['source'] ?? null,
            'verify' => $meta['verify'] ?? null,
            'cloud_id' => $meta['cloud_id'] ?? null,
            'is_selfie' => (bool) ($meta['is_selfie'] ?? false),
            'attendance_type' => $meta['attendance_type'] ?? ((string) $log->status_scan === '1' ? 'pulang' : 'masuk'),
            'has_location' => (bool) ($meta['has_location'] ?? false),
            'latitude' => $meta['latitude'] ?? null,
            'longitude' => $meta['longitude'] ?? null,
            'distance_meters' => $meta['distance_meters'] ?? null,
            'within_office_radius' => $meta['within_office_radius'] ?? null,
            'attendance_radius_required' => $meta['attendance_radius_required'] ?? null,
            'office_center' => [
                'latitude' => HrAttendanceReportService::ATTENDANCE_CENTER_LATITUDE,
                'longitude' => HrAttendanceReportService::ATTENDANCE_CENTER_LONGITUDE,
                'radius_meters' => HrAttendanceReportService::ATTENDANCE_RADIUS_METERS,
            ],
            'google_maps_url' => $meta['google_maps_url'] ?? null,
            'google_maps_directions_url' => ($meta['has_location'] ?? false)
                ? sprintf(
                    'https://www.google.com/maps/dir/%.7f,%.7f/%.7f,%.7f',
                    HrAttendanceReportService::ATTENDANCE_CENTER_LATITUDE,
                    HrAttendanceReportService::ATTENDANCE_CENTER_LONGITUDE,
                    (float) $meta['latitude'],
                    (float) $meta['longitude']
                )
                : null,
            'geocode_status' => $geocode['status'],
            'address' => $geocode['full_address'],
            'short_address' => $geocode['short_address'],
            'address_components' => $geocode['address_components'],
            'visit_note' => $meta['visit_note'] ?? null,
            'has_photo' => (bool) ($meta['has_photo'] ?? false),
            'photo_exists' => $photoLocation !== null,
        ];
    }

    public function reverseGeocodeCoordinates(float $latitude, float $longitude): array
    {
        return $this->reverseGeocode($latitude, $longitude);
    }

    public function streamSelfiePhoto(FingerspotAttendanceLog $log): StreamedResponse
    {
        $photoLocation = $this->resolveSelfiePhotoFile($log);
        abort_unless($photoLocation !== null, 404, 'Foto selfie absensi tidak ditemukan.');

        [$disk, $path] = $photoLocation;

        return Storage::disk($disk)->response($path, basename($path), [
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    public function resolveSelfiePhotoFile(FingerspotAttendanceLog $log): ?array
    {
        $rawPayload = $log->raw_payload;
        if (is_string($rawPayload)) {
            $decoded = json_decode($rawPayload, true);
            $payload = is_array($decoded) ? $decoded : [];
        } else {
            $payload = is_array($rawPayload) ? $rawPayload : [];
        }

        $photoPath = isset($payload['photo_path']) && is_string($payload['photo_path'])
            ? ltrim(str_replace('\\', '/', trim($payload['photo_path'])), '/')
            : '';

        if (
            $photoPath === ''
            || str_contains($photoPath, '..')
            || ! preg_match('#^selfie-attendance/[A-Za-z0-9_.-]+$#', $photoPath)
        ) {
            return null;
        }

        foreach (['public', 'local'] as $disk) {
            if (Storage::disk($disk)->exists($photoPath)) {
                return [$disk, $photoPath];
            }
        }

        return null;
    }

    private function reverseGeocode(float $latitude, float $longitude): array
    {
        $cacheKey = sprintf(
            'hr_attendance_geocode:%s:%s',
            number_format($latitude, 6, '.', ''),
            number_format($longitude, 6, '.', '')
        );
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ($cached['status'] ?? null) === 'resolved') {
            return $cached;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'HRIS-HompimPlay/1.0 (Attendance Location Verification)',
                'Accept-Language' => 'id,en;q=0.8',
            ])
                ->timeout(5)
                ->get('https://nominatim.openstreetmap.org/reverse', [
                    'format' => 'jsonv2',
                    'lat' => sprintf('%.7f', $latitude),
                    'lon' => sprintf('%.7f', $longitude),
                    'zoom' => 18,
                    'addressdetails' => 1,
                ]);

            if (! $response->successful()) {
                return [
                    'status' => 'unavailable',
                    'full_address' => null,
                    'short_address' => null,
                    'address_components' => null,
                ];
            }

            $data = $response->json();
            $displayName = is_array($data) && isset($data['display_name']) && is_string($data['display_name'])
                ? trim($data['display_name'])
                : '';

            if ($displayName === '') {
                return [
                    'status' => 'unavailable',
                    'full_address' => null,
                    'short_address' => null,
                    'address_components' => null,
                ];
            }

            $addr = is_array($data['address'] ?? null) ? $data['address'] : [];
            $road = trim(implode(' ', array_filter([
                $addr['road'] ?? $addr['pedestrian'] ?? $addr['footway'] ?? $addr['amenity'] ?? $addr['building'] ?? null,
                $addr['house_number'] ?? null,
            ])));
            $area = $addr['neighbourhood'] ?? $addr['suburb'] ?? $addr['village'] ?? $addr['hamlet'] ?? null;
            $district = $addr['city_district'] ?? $addr['subdistrict'] ?? $addr['municipality'] ?? null;
            $city = $addr['city'] ?? $addr['town'] ?? $addr['county'] ?? $addr['regency'] ?? null;
            $state = $addr['state'] ?? null;
            $postcode = $addr['postcode'] ?? null;

            $shortParts = array_values(array_unique(array_filter([
                $road !== '' ? $road : ($data['name'] ?? null),
                $area,
                $district,
                $city,
            ])));

            $result = [
                'status' => 'resolved',
                'full_address' => $displayName,
                'short_address' => $shortParts !== [] ? implode(', ', $shortParts) : $displayName,
                'address_components' => [
                    'place_name' => $data['name'] ?? null,
                    'road' => $road !== '' ? $road : null,
                    'area' => $area,
                    'district' => $district,
                    'city' => $city,
                    'state' => $state,
                    'postcode' => $postcode,
                ],
            ];

            Cache::put($cacheKey, $result, now()->addDays(30));

            return $result;
        } catch (\Throwable $exception) {
            Log::info('Reverse geocoding attendance log unavailable.', [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'error' => $exception->getMessage(),
            ]);

            return [
                'status' => 'unavailable',
                'full_address' => null,
                'short_address' => null,
                'address_components' => null,
            ];
        }
    }
}
