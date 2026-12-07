(function (window, document) {
    'use strict';

    const encoder = new TextEncoder();
    const crcTable = new Uint32Array(256);

    for (let index = 0; index < crcTable.length; index += 1) {
        let value = index;
        for (let bit = 0; bit < 8; bit += 1) {
            value = value & 1 ? 0xedb88320 ^ (value >>> 1) : value >>> 1;
        }
        crcTable[index] = value >>> 0;
    }

    function crc32(bytes) {
        let crc = 0xffffffff;
        bytes.forEach(function (byte) {
            crc = crcTable[(crc ^ byte) & 0xff] ^ (crc >>> 8);
        });
        return (crc ^ 0xffffffff) >>> 0;
    }

    function append16(bytes, value) {
        bytes.push(value & 0xff, (value >>> 8) & 0xff);
    }

    function append32(bytes, value) {
        bytes.push(value & 0xff, (value >>> 8) & 0xff, (value >>> 16) & 0xff, (value >>> 24) & 0xff);
    }

    function concatBytes(chunks) {
        const totalLength = chunks.reduce(function (total, chunk) {
            return total + chunk.length;
        }, 0);
        const result = new Uint8Array(totalLength);
        let offset = 0;

        chunks.forEach(function (chunk) {
            result.set(chunk, offset);
            offset += chunk.length;
        });

        return result;
    }

    function createZip(files) {
        const localChunks = [];
        const centralChunks = [];
        let localOffset = 0;

        files.forEach(function (file) {
            const name = encoder.encode(file.name);
            const data = encoder.encode(file.content);
            const checksum = crc32(data);
            const localHeader = [];
            append32(localHeader, 0x04034b50);
            append16(localHeader, 20);
            append16(localHeader, 0x0800);
            append16(localHeader, 0);
            append16(localHeader, 0);
            append16(localHeader, 0x21);
            append32(localHeader, checksum);
            append32(localHeader, data.length);
            append32(localHeader, data.length);
            append16(localHeader, name.length);
            append16(localHeader, 0);
            const localHeaderBytes = new Uint8Array(localHeader);

            localChunks.push(localHeaderBytes, name, data);

            const centralHeader = [];
            append32(centralHeader, 0x02014b50);
            append16(centralHeader, 20);
            append16(centralHeader, 20);
            append16(centralHeader, 0x0800);
            append16(centralHeader, 0);
            append16(centralHeader, 0);
            append16(centralHeader, 0x21);
            append32(centralHeader, checksum);
            append32(centralHeader, data.length);
            append32(centralHeader, data.length);
            append16(centralHeader, name.length);
            append16(centralHeader, 0);
            append16(centralHeader, 0);
            append16(centralHeader, 0);
            append16(centralHeader, 0);
            append32(centralHeader, 0);
            append32(centralHeader, localOffset);
            const centralHeaderBytes = new Uint8Array(centralHeader);

            centralChunks.push(centralHeaderBytes, name);
            localOffset += localHeaderBytes.length + name.length + data.length;
        });

        const centralDirectory = concatBytes(centralChunks);
        const endRecord = [];
        append32(endRecord, 0x06054b50);
        append16(endRecord, 0);
        append16(endRecord, 0);
        append16(endRecord, files.length);
        append16(endRecord, files.length);
        append32(endRecord, centralDirectory.length);
        append32(endRecord, localOffset);
        append16(endRecord, 0);

        return concatBytes([
            concatBytes(localChunks),
            centralDirectory,
            new Uint8Array(endRecord),
        ]);
    }

    function xmlEscape(value) {
        return String(value ?? '')
            .replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/g, '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&apos;');
    }

    function columnName(number) {
        let name = '';
        while (number > 0) {
            const remainder = (number - 1) % 26;
            name = String.fromCharCode(65 + remainder) + name;
            number = Math.floor((number - 1) / 26);
        }
        return name;
    }

    function makeWorksheet(rows) {
        const sheetRows = rows.map(function (row, rowIndex) {
            const cells = row.map(function (value, columnIndex) {
                const reference = columnName(columnIndex + 1) + (rowIndex + 1);
                return '<c r="' + reference + '" t="inlineStr"><is><t xml:space="preserve">' +
                    xmlEscape(value) + '</t></is></c>';
            }).join('');
            return '<row r="' + (rowIndex + 1) + '">' + cells + '</row>';
        }).join('');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
            '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' +
            '<sheetData>' + sheetRows + '</sheetData></worksheet>';
    }

    function buildWorkbook(sheets) {
        const sheetDefinitions = sheets.map(function (sheet, index) {
            return {
                name: String(sheet.name || ('Report ' + (index + 1))).slice(0, 31),
                path: 'worksheets/sheet' + (index + 1) + '.xml',
                rows: sheet.rows || [],
            };
        });
        const files = [
            {
                name: '[Content_Types].xml',
                content: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
                    '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' +
                    '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' +
                    '<Default Extension="xml" ContentType="application/xml"/>' +
                    '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' +
                    sheetDefinitions.map(function (sheet) {
                        return '<Override PartName="/xl/' + sheet.path + '" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
                    }).join('') +
                    '</Types>',
            },
            {
                name: '_rels/.rels',
                content: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
                    '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' +
                    '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>' +
                    '</Relationships>',
            },
            {
                name: 'xl/workbook.xml',
                content: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
                    '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" ' +
                    'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' +
                    sheetDefinitions.map(function (sheet, index) {
                        return '<sheet name="' + xmlEscape(sheet.name) + '" sheetId="' + (index + 1) + '" r:id="rId' + (index + 1) + '"/>';
                    }).join('') +
                    '</sheets></workbook>',
            },
            {
                name: 'xl/_rels/workbook.xml.rels',
                content: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
                    '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' +
                    sheetDefinitions.map(function (sheet, index) {
                        return '<Relationship Id="rId' + (index + 1) + '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="' + sheet.path + '"/>';
                    }).join('') +
                    '</Relationships>',
            },
        ];

        sheetDefinitions.forEach(function (sheet) {
            files.push({
                name: 'xl/' + sheet.path,
                content: makeWorksheet(sheet.rows),
            });
        });

        return createZip(files);
    }

    function cellText(cell) {
        if (cell.classList.contains('print-hide-column') || cell.classList.contains('no-print')) {
            return '';
        }

        const style = window.getComputedStyle(cell);
        if (style.display === 'none' || style.visibility === 'hidden') {
            return '';
        }

        return (cell.innerText || cell.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function hiddenColumnIndexes(table) {
        const header = table.tHead && table.tHead.rows.length
            ? table.tHead.rows[0]
            : table.rows[0];
        const indexes = new Set();
        let column = 0;

        if (!header) {
            return indexes;
        }

        Array.from(header.cells).forEach(function (cell) {
            if (cell.classList.contains('print-hide-column') || cell.classList.contains('no-print')) {
                for (let offset = 0; offset < cell.colSpan; offset += 1) {
                    indexes.add(column + offset);
                }
            }
            column += Math.max(1, cell.colSpan || 1);
        });

        return indexes;
    }

    function tableRows(table) {
        const hiddenColumns = hiddenColumnIndexes(table);
        return Array.from(table.rows).map(function (row) {
            const values = [];
            let column = 0;
            Array.from(row.cells).forEach(function (cell) {
                const text = cellText(cell);
                const span = Math.max(1, cell.colSpan || 1);
                for (let index = 0; index < span; index += 1) {
                    if (!hiddenColumns.has(column + index)) {
                        values.push(index === 0 ? text : '');
                    }
                }
                column += span;
            });
            return values;
        }).filter(function (row) {
            return row.some(function (value) { return value !== ''; });
        });
    }

    function exportVisibleReport() {
        const root = document.querySelector('.page-wrapper .content') || document.body;
        const tables = Array.from(root.querySelectorAll('table')).filter(function (table) {
            return !table.closest('.modal, .dataTables_scrollHead, .dataTables_scrollFoot') &&
                table.getClientRects().length > 0;
        });

        if (tables.length === 0) {
            if (window.Swal) {
                window.Swal.fire('Nothing to export', 'There are no visible report tables to export.', 'info');
            } else {
                window.alert('There are no visible report tables to export.');
            }
            return;
        }

        const sheets = tables.map(function (table, index) {
            return { name: 'Report ' + (index + 1), rows: tableRows(table) };
        }).filter(function (sheet) {
            return sheet.rows.length > 0;
        });

        if (sheets.length === 0) {
            if (window.Swal) {
                window.Swal.fire('Nothing to export', 'The visible report tables do not contain exportable rows.', 'info');
            } else {
                window.alert('The visible report tables do not contain exportable rows.');
            }
            return;
        }

        const title = root.querySelector('.page-title h4') || document.querySelector('title');
        const baseName = (title ? title.textContent : 'Report')
            .trim()
            .replace(/[^\w-]+/g, '-')
            .replace(/^-+|-+$/g, '') || 'Report';
        const workbook = buildWorkbook(sheets);
        const blob = new Blob([workbook], {
            type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = baseName + '.xlsx';
        link.click();
        window.setTimeout(function () {
            URL.revokeObjectURL(url);
        }, 1000);
    }

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-report-export]');
        if (!button) {
            return;
        }

        event.preventDefault();
        if (button.dataset.reportExport === 'xlsx') {
            exportVisibleReport();
            return;
        }

        window.print();
    });

    window.ReportExport = { buildWorkbook: buildWorkbook };
})(window, document);
