/**
 * A small zip writer for the browser - window.FitsmZip.
 *
 * Written for the Report Packs PowerPoint export (Report-Pack-Slides-Design, 11 December 2026):
 * a .pptx is a zip of XML files and pictures. FreeITSM has no build step and no npm packages,
 * and a zip that only STORES (no compression) is about a hundred lines, so it is written here
 * rather than vendored.
 *
 * Usage:
 *   const z = FitsmZip.create();
 *   z.add('folder/file.xml', '<xml/>');          // a string is written as UTF-8
 *   z.add('media/picture.png', uint8Array);       // bytes as they are
 *   const blob = z.blob('application/zip');
 *
 * Stored, not deflated: the PNGs inside a .pptx are compressed already, and PowerPoint, Word,
 * Excel, LibreOffice and every unzip tool read stored entries. The file is somewhat larger than
 * one PowerPoint itself would save; nothing else differs.
 *
 * TRAP: names are flagged UTF-8 (general purpose bit 11). Without the flag an unzip tool reads
 * a non-ASCII name in the old DOS code page and the part cannot be found.
 *
 * @wiki Report-Pack-Slides-Developer-Guide
 */
(function () {
    'use strict';

    /** The CRC-32 table (polynomial 0xEDB88320), built once. */
    const CRC_TABLE = (() => {
        const t = new Uint32Array(256);
        for (let n = 0; n < 256; n++) {
            let c = n;
            for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1;
            t[n] = c >>> 0;
        }
        return t;
    })();

    /** The CRC-32 of some bytes, as the zip format wants it. */
    function crc32(bytes) {
        let c = 0xFFFFFFFF;
        for (let i = 0; i < bytes.length; i++) c = CRC_TABLE[(c ^ bytes[i]) & 0xFF] ^ (c >>> 8);
        return (c ^ 0xFFFFFFFF) >>> 0;
    }

    /** Little-endian writers into a DataView. */
    function u16(v, o, n) { v.setUint16(o, n, true); }
    function u32(v, o, n) { v.setUint32(o, n >>> 0, true); }

    /** The DOS date and time zip stores for each entry - now, in local time as zip expects. */
    function dosStamp() {
        const d = new Date();
        const time = (d.getHours() << 11) | (d.getMinutes() << 5) | Math.floor(d.getSeconds() / 2);
        const date = ((d.getFullYear() - 1980) << 9) | ((d.getMonth() + 1) << 5) | d.getDate();
        return { time, date };
    }

    /** A new, empty zip. */
    function create() {
        const enc = new TextEncoder();
        const entries = [];   // {name: Uint8Array, data: Uint8Array, crc, offset}
        let offset = 0;
        const parts = [];
        const stamp = dosStamp();

        /** Adds a file; data is a string (UTF-8) or a Uint8Array. Names use forward slashes. */
        function add(name, data) {
            const nameBytes = enc.encode(String(name));
            const bytes = typeof data === 'string' ? enc.encode(data) : data;
            const crc = crc32(bytes);
            const head = new DataView(new ArrayBuffer(30));
            u32(head, 0, 0x04034b50);         // local file header
            u16(head, 4, 20);                 // version needed: 2.0
            u16(head, 6, 0x0800);             // flags: names are UTF-8 (see the TRAP above)
            u16(head, 8, 0);                  // method: stored
            u16(head, 10, stamp.time);
            u16(head, 12, stamp.date);
            u32(head, 14, crc);
            u32(head, 18, bytes.length);      // compressed size = size, as it is stored
            u32(head, 22, bytes.length);
            u16(head, 26, nameBytes.length);
            u16(head, 28, 0);                 // no extra field
            parts.push(new Uint8Array(head.buffer), nameBytes, bytes);
            entries.push({ name: nameBytes, size: bytes.length, crc, offset });
            offset += 30 + nameBytes.length + bytes.length;
        }

        /** Finishes the zip - the central directory and its end record - and returns it as a Blob. */
        function blob(type) {
            const dirStart = offset;
            const dir = [];
            let dirSize = 0;
            entries.forEach(e => {
                const h = new DataView(new ArrayBuffer(46));
                u32(h, 0, 0x02014b50);        // central directory header
                u16(h, 4, 20);                // made by: 2.0
                u16(h, 6, 20);                // version needed
                u16(h, 8, 0x0800);            // UTF-8 names
                u16(h, 10, 0);                // stored
                u16(h, 12, stamp.time);
                u16(h, 14, stamp.date);
                u32(h, 16, e.crc);
                u32(h, 20, e.size);
                u32(h, 24, e.size);
                u16(h, 28, e.name.length);
                u16(h, 30, 0); u16(h, 32, 0); u16(h, 34, 0); u16(h, 36, 0);
                u32(h, 38, 0);                // external attributes
                u32(h, 42, e.offset);
                dir.push(new Uint8Array(h.buffer), e.name);
                dirSize += 46 + e.name.length;
            });
            const end = new DataView(new ArrayBuffer(22));
            u32(end, 0, 0x06054b50);          // end of central directory
            u16(end, 4, 0); u16(end, 6, 0);
            u16(end, 8, entries.length);
            u16(end, 10, entries.length);
            u32(end, 12, dirSize);
            u32(end, 16, dirStart);
            u16(end, 20, 0);
            return new Blob([...parts, ...dir, new Uint8Array(end.buffer)], { type: type || 'application/zip' });
        }

        return { add, blob };
    }

    window.FitsmZip = { create, crc32 };
})();
