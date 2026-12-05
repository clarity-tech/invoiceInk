<?php

use App\Support\PhoneNumber;

test('normalizes a national number to E.164 using the country hint', function () {
    expect(PhoneNumber::normalize('(415) 555-2671', 'US'))->toBe('+14155552671');
    expect(PhoneNumber::normalize('020 7183 8750', 'GB'))->toBe('+442071838750');
    expect(PhoneNumber::normalize('098765 43210', 'IN'))->toBe('+919876543210');
});

test('passes an already E.164 number through unchanged', function () {
    expect(PhoneNumber::normalize('+14155552671', null))->toBe('+14155552671');
    expect(PhoneNumber::normalize('+919876543210', 'IN'))->toBe('+919876543210');
});

test('returns null for blank or unparseable input', function () {
    expect(PhoneNumber::normalize(null, 'US'))->toBeNull();
    expect(PhoneNumber::normalize('', 'US'))->toBeNull();
    expect(PhoneNumber::normalize('   ', 'US'))->toBeNull();
    expect(PhoneNumber::normalize('not a phone', 'US'))->toBeNull();
});

test('formats a stored E.164 number for display', function () {
    expect(PhoneNumber::format('+14155552671'))->toBe('+1 415-555-2671');
    expect(PhoneNumber::format('+442071838750'))->toBe('+44 20 7183 8750');
});

test('format returns null for blank input', function () {
    expect(PhoneNumber::format(null))->toBeNull();
    expect(PhoneNumber::format(''))->toBeNull();
});

test('links a mobile number to a WhatsApp chat by its digits', function () {
    expect(PhoneNumber::whatsAppUrl('+919876543210'))->toBe('https://wa.me/919876543210');
    expect(PhoneNumber::whatsAppUrl('+971501234567'))->toBe('https://wa.me/971501234567');
});

test('links a number whose plan does not separate mobiles from landlines', function () {
    // US and Canadian numbers can be either, so they are given the benefit of the doubt.
    expect(PhoneNumber::whatsAppUrl('+14155552671'))->toBe('https://wa.me/14155552671');
});

test('gives a landline no WhatsApp link', function () {
    expect(PhoneNumber::whatsAppUrl('+914023456789'))->toBeNull();
    expect(PhoneNumber::whatsAppUrl('+442071838750'))->toBeNull();
});

test('gives a blank, invalid or unparseable number no WhatsApp link', function () {
    expect(PhoneNumber::whatsAppUrl(null))->toBeNull();
    expect(PhoneNumber::whatsAppUrl(''))->toBeNull();
    expect(PhoneNumber::whatsAppUrl('+91123'))->toBeNull();
    expect(PhoneNumber::whatsAppUrl('not a phone'))->toBeNull();
});
