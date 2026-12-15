/**
 * Shared Offline Jalali (Shamsi) Date/Time & Datepicker Utilities for Pachin OMS/WMS.
 * Stores/submits strictly Gregorian YYYY-MM-DD to APIs & DB while presenting 100% Shamsi UI.
 */
(function (global) {
    'use strict';

    const PERSIAN_MONTHS = [
        '', 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
        'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'
    ];

    const FA_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

    function toEnDigits(str) {
        return String(str ?? '')
            .replace(/[۰-۹]/g, ch => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(ch)))
            .replace(/[٠-٩]/g, ch => String('٠١٢٣٤٥٦٧٨٩'.indexOf(ch)));
    }

    function toFaDigits(str) {
        return String(str ?? '').replace(/\d/g, d => FA_DIGITS[Number(d)] || d);
    }

    function pad2(n) {
        return String(n).padStart(2, '0');
    }

    function gregorianToJalali(gy, gm, gd) {
        gy = parseInt(gy, 10);
        gm = parseInt(gm, 10);
        gd = parseInt(gd, 10);
        const g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        const gy2 = (gm > 2) ? (gy + 1) : gy;
        let days = 355666 + (365 * gy) + Math.floor((gy2 + 3) / 4) - Math.floor((gy2 + 99) / 100) + Math.floor((gy2 + 399) / 400) + gd + g_d_m[gm - 1];
        let jy = -1595 + (33 * Math.floor(days / 12053));
        days %= 12053;
        jy += 4 * Math.floor(days / 1461);
        days %= 1461;
        if (days > 365) {
            jy += Math.floor((days - 1) / 365);
            days = (days - 1) % 365;
        }
        let jm, jd;
        if (days < 186) {
            jm = 1 + Math.floor(days / 31);
            jd = 1 + (days % 31);
        } else {
            jm = 7 + Math.floor((days - 186) / 30);
            jd = 1 + ((days - 186) % 30);
        }
        return [jy, jm, jd];
    }

    function jalaliToGregorian(jy, jm, jd) {
        jy = parseInt(jy, 10);
        jm = parseInt(jm, 10);
        jd = parseInt(jd, 10);
        jy += 1595;
        let days = -355668 + (365 * jy) + (Math.floor(jy / 33) * 8) + Math.floor(((jy % 33) + 3) / 4) + jd + ((jm < 7) ? (jm - 1) * 31 : ((jm - 7) * 30) + 186);
        let gy = 400 * Math.floor(days / 146097);
        days %= 146097;
        if (days > 36524) {
            gy += 100 * Math.floor(--days / 36524);
            days %= 36524;
            if (days >= 365) days++;
        }
        gy += 4 * Math.floor(days / 1461);
        days %= 1461;
        if (days > 365) {
            gy += Math.floor((days - 1) / 365);
            days = (days - 1) % 365;
        }
        let gd = days + 1;
        const sal_a = [0, 31, ((gy % 4 === 0 && gy % 100 !== 0) || (gy % 400 === 0)) ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        let gm = 0;
        for (gm = 0; gm < 13 && gd > sal_a[gm]; gm++) {
            gd -= sal_a[gm];
        }
        return [gy, gm, gd];
    }

    function isJalaliLeap(jy) {
        const mod = ((jy - 474) % 2820 + 2820) % 2820;
        return (((mod + 474 + 38) * 682) % 2816) < 682;
    }

    function jalaliMonthDays(jy, jm) {
        if (jm <= 6) return 31;
        if (jm <= 11) return 30;
        return isJalaliLeap(jy) ? 30 : 29;
    }

    function parseGregorianParts(input) {
        if (!input) return null;
        if (input instanceof Date) {
            if (isNaN(input.getTime())) return null;
            return {
                y: input.getFullYear(),
                m: input.getMonth() + 1,
                d: input.getDate(),
                hh: input.getHours(),
                mm: input.getMinutes(),
                hasTime: true,
            };
        }
        const s = toEnDigits(String(input).trim());
        const m = s.match(/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[T\s](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?/);
        if (!m) return null;
        return {
            y: parseInt(m[1], 10),
            m: parseInt(m[2], 10),
            d: parseInt(m[3], 10),
            hh: m[4] !== undefined ? parseInt(m[4], 10) : 0,
            mm: m[5] !== undefined ? parseInt(m[5], 10) : 0,
            hasTime: m[4] !== undefined,
        };
    }

    function gregorianStrToJalaliStr(gregStr, useFaDigits = true) {
        const p = parseGregorianParts(gregStr);
        if (!p) return '';
        const [jy, jm, jd] = gregorianToJalali(p.y, p.m, p.d);
        const out = `${jy}/${pad2(jm)}/${pad2(jd)}`;
        return useFaDigits ? toFaDigits(out) : out;
    }

    function formatDate(val, useFaDigits = true) {
        if (!val) return '—';
        const out = gregorianStrToJalaliStr(val, useFaDigits);
        return out || toFaDigits(String(val));
    }

    function formatDateTime(val, useFaDigits = true) {
        if (!val) return '—';
        const p = parseGregorianParts(val);
        if (!p) return toFaDigits(String(val));
        const [jy, jm, jd] = gregorianToJalali(p.y, p.m, p.d);
        const base = `${jy}/${pad2(jm)}/${pad2(jd)}`;
        const out = p.hasTime ? `${base} ${pad2(p.hh)}:${pad2(p.mm)}` : base;
        return useFaDigits ? toFaDigits(out) : out;
    }

    function jalaliInputToGregorian(val) {
        const s = toEnDigits(String(val || '').trim()).replace(/-/g, '/');
        const m = s.match(/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/);
        if (!m) return '';
        const jy = parseInt(m[1], 10);
        const jm = parseInt(m[2], 10);
        const jd = parseInt(m[3], 10);
        if (jy < 1300 || jy > 1500 || jm < 1 || jm > 12 || jd < 1 || jd > 31) return '';
        const [gy, gm, gd] = jalaliToGregorian(jy, jm, jd);
        return `${gy}-${pad2(gm)}-${pad2(gd)}`;
    }

    function getTodayGregorianYmd() {
        const d = new Date();
        return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
    }

    function getShamsiMonthRange(jy, jm) {
        const days = jalaliMonthDays(jy, jm);
        const [gy1, gm1, gd1] = jalaliToGregorian(jy, jm, 1);
        const [gy2, gm2, gd2] = jalaliToGregorian(jy, jm, days);
        return {
            jy,
            jm,
            label: `${PERSIAN_MONTHS[jm]} ${toFaDigits(jy)}`,
            dateFrom: `${gy1}-${pad2(gm1)}-${pad2(gd1)}`,
            dateTo: `${gy2}-${pad2(gm2)}-${pad2(gd2)}`,
        };
    }

    function getShamsiMonthOptions(count = 14) {
        const now = new Date();
        let [jy, jm] = gregorianToJalali(now.getFullYear(), now.getMonth() + 1, now.getDate());
        const list = [];
        for (let i = 0; i < count; i++) {
            const r = getShamsiMonthRange(jy, jm);
            list.push({
                value: `${jy}-${pad2(jm)}`,
                label: r.label,
                jy,
                jm,
                dateFrom: r.dateFrom,
                dateTo: r.dateTo,
            });
            jm -= 1;
            if (jm < 1) {
                jm = 12;
                jy -= 1;
            }
        }
        return list;
    }

    function resolveEl(elOrSelector) {
        if (!elOrSelector) return null;
        if (typeof elOrSelector === 'string') {
            return document.querySelector(elOrSelector);
        }
        return elOrSelector;
    }

    function setPickerValue(visibleElOrSel, hiddenElOrSel, gregYmd) {
        const visEl = resolveEl(visibleElOrSel);
        const hidEl = resolveEl(hiddenElOrSel);
        const normalized = gregYmd ? toEnDigits(String(gregYmd).trim()).slice(0, 10) : '';
        if (hidEl) {
            hidEl.value = /^\d{4}-\d{2}-\d{2}$/.test(normalized) ? normalized : '';
        }
        if (visEl) {
            visEl.value = hidEl && hidEl.value ? gregorianStrToJalaliStr(hidEl.value, false) : '';
        }
    }

    function attachShamsiPicker(visibleElOrSel, hiddenElOrSel, opts = {}) {
        const visEl = resolveEl(visibleElOrSel);
        const hidEl = resolveEl(hiddenElOrSel);
        if (!visEl || !hidEl) return null;

        if (opts.defaultGregorian !== undefined && opts.defaultGregorian !== null) {
            setPickerValue(visEl, hidEl, opts.defaultGregorian);
        } else if (hidEl.value) {
            setPickerValue(visEl, hidEl, hidEl.value);
        }

        const fireChange = () => {
            if (typeof opts.onChange === 'function') {
                opts.onChange(hidEl.value, visEl.value);
            }
        };

        if (typeof global.jQuery !== 'undefined' && typeof global.jQuery.fn.persianDatepicker === 'function') {
            const $vis = global.jQuery(visEl);
            const hasInitial = Boolean(hidEl.value);
            const pickerInst = $vis.persianDatepicker({
                format: 'YYYY/MM/DD',
                autoClose: true,
                initialValue: hasInitial,
                initialValueType: 'gregorian',
                persianDigit: false,
                calendar: { persian: { locale: 'fa' } },
                onSelect: function (unix) {
                    const dt = new Date(unix);
                    const gStr = `${dt.getFullYear()}-${pad2(dt.getMonth() + 1)}-${pad2(dt.getDate())}`;
                    hidEl.value = gStr;
                    visEl.value = gregorianStrToJalaliStr(gStr, false);
                    fireChange();
                }
            });
            if (hidEl.value) {
                const p = parseGregorianParts(hidEl.value);
                if (p && pickerInst && typeof pickerInst.setDate === 'function') {
                    try {
                        pickerInst.setDate(new Date(p.y, p.m - 1, p.d).getTime());
                    } catch (e) { /* ignore */ }
                }
                visEl.value = gregorianStrToJalaliStr(hidEl.value, false);
            } else {
                visEl.value = '';
            }
        }

        visEl.addEventListener('change', function () {
            const raw = visEl.value.trim();
            if (!raw) {
                hidEl.value = '';
                fireChange();
                return;
            }
            const g = jalaliInputToGregorian(raw);
            if (g) {
                hidEl.value = g;
                visEl.value = gregorianStrToJalaliStr(g, false);
                fireChange();
            }
        });

        visEl.addEventListener('keydown', function (e) {
            if ((e.key === 'Backspace' || e.key === 'Delete') && visEl.selectionStart === 0 && visEl.selectionEnd === visEl.value.length) {
                visEl.value = '';
                hidEl.value = '';
                fireChange();
            }
        });

        return {
            setGregorian: (g) => setPickerValue(visEl, hidEl, g),
            getGregorian: () => hidEl.value || '',
            clear: () => {
                setPickerValue(visEl, hidEl, '');
                fireChange();
            }
        };
    }

    global.OmsJalali = {
        PERSIAN_MONTHS,
        toEnDigits,
        toFaDigits,
        gregorianToJalali,
        jalaliToGregorian,
        isJalaliLeap,
        jalaliMonthDays,
        gregorianStrToJalaliStr,
        jalaliInputToGregorian,
        formatDate,
        formatDateTime,
        getTodayGregorianYmd,
        getShamsiMonthRange,
        getShamsiMonthOptions,
        setPickerValue,
        attachShamsiPicker,
    };
})(window);
