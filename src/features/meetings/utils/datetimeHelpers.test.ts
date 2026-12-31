/**
 * Tests for datetime helper functions used in meeting forms.
 * Verifies that WIB (+07:00) wall-clock formatting is timezone-agnostic across CI (UTC) and browser locales.
 */

import { describe, it, expect } from 'vitest';
import { toBackendDatetime, toDatetimeLocal } from './datetimeHelpers';

describe('toBackendDatetime', () => {
  it('appends seconds when missing', () => {
    const result = toBackendDatetime('2026-05-12T08:00');
    expect(result).toMatch(/^2026-05-12T08:00:00/);
  });

  it('preserves the exact hour from input without shifting', () => {
    const result = toBackendDatetime('2026-05-12T08:00');
    expect(result.substring(11, 13)).toBe('08');
  });

  it('preserves the exact minute from input', () => {
    const result = toBackendDatetime('2026-05-12T14:30');
    expect(result.substring(14, 16)).toBe('30');
  });

  it('includes +07:00 WIB timezone offset in result', () => {
    const result = toBackendDatetime('2026-05-12T08:00');
    expect(result).toBe('2026-05-12T08:00:00+07:00');
  });

  it('returns empty string for empty input', () => {
    expect(toBackendDatetime('')).toBe('');
  });

  it('does not shift hours when round-tripping backend wall-clock ISO through toDatetimeLocal regardless of runner TZ', () => {
    // Meeting::serializeDate formats stored Asia/Jakarta wall-clock time as Y-m-d\TH:i:s
    const userInput = '2026-05-12T08:00';
    const sentToBackend = toBackendDatetime(userInput);
    const backendSerializedIso = sentToBackend.slice(0, 19);

    const displayedBack = toDatetimeLocal(backendSerializedIso);
    expect(displayedBack).toBe(userInput);
  });

  it('handles noon correctly', () => {
    const result = toBackendDatetime('2026-05-12T12:00');
    expect(result.substring(11, 13)).toBe('12');
  });

  it('handles midnight correctly', () => {
    const result = toBackendDatetime('2026-05-12T00:00');
    expect(result.substring(11, 13)).toBe('00');
  });
});

describe('toDatetimeLocal', () => {
  it('returns empty string for empty input', () => {
    expect(toDatetimeLocal('')).toBe('');
  });

  it('returns empty string for malformed non-ISO input', () => {
    expect(toDatetimeLocal('not-a-date')).toBe('');
  });

  it('extracts YYYY-MM-DDTHH:mm from ISO string without timezone shift', () => {
    expect(toDatetimeLocal('2026-05-14T08:30:00.000000Z')).toBe('2026-05-14T08:30');
    expect(toDatetimeLocal('2026-05-14T15:45:00+07:00')).toBe('2026-05-14T15:45');
  });
});
