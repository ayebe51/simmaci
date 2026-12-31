/**
 * Shared WIB (+07:00) datetime form conversion helpers for meeting forms.
 * Avoids browser/CI local timezone (`Date.getHours()`) shifts.
 */

/**
 * Convert a datetime-local string (e.g. "2026-05-09T18:00") to the ISO 8601
 * format with explicit WIB (+07:00) offset expected by the backend.
 */
export function toBackendDatetime(datetimeLocal: string): string {
  if (!datetimeLocal) return datetimeLocal;
  const withSeconds = datetimeLocal.length === 16 ? `${datetimeLocal}:00` : datetimeLocal;
  return `${withSeconds}+07:00`;
}

/**
 * Convert an ISO 8601 datetime from backend to datetime-local input format (YYYY-MM-DDTHH:mm).
 * Preserves the wall-clock WIB timestamp directly without browser-local timezone conversion.
 */
export function toDatetimeLocal(iso: string): string {
  if (!iso) return '';
  const match = iso.match(/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/);
  if (match) return `${match[1]}T${match[2]}`;
  return '';
}
