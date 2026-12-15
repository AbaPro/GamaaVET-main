(function (window, document, $) {
    'use strict';

    const TABLE_SELECTOR = 'table.js-datatable';
    const ACTION_HEADER_PATTERN = /^(action|actions)$/i;
    const SELECT_ALL_TITLE = 'Select all rows on this page';

    function normaliseText(value) {
        return String(value == null ? '' : value)
            .replace(/\u00a0/g, ' ')
            .replace(/[\t\r ]+/g, ' ')
            .replace(/\n\s+/g, '\n')
            .trim();
    }

    function isPlaceholderRow(row, columnCount) {
        if (!row || row.cells.length !== 1) {
            return false;
        }

        const colspan = parseInt(row.cells[0].getAttribute('colspan') || '1', 10);
        return colspan >= columnCount;
    }

    function prepareEmptyState(table) {
        const headerCount = table.tHead && table.tHead.rows.length
            ? table.tHead.rows[table.tHead.rows.length - 1].cells.length
            : 0;

        if (!table.tBodies.length || table.tBodies[0].rows.length !== 1) {
            return;
        }

        const row = table.tBodies[0].rows[0];
        if (!isPlaceholderRow(row, headerCount)) {
            return;
        }

        table.dataset.emptyMessage = normaliseText(row.cells[0].textContent) || 'No records found.';
        row.remove();
    }

    function firstColumnCanBeReused(table) {
        if (!table.tHead || !table.tHead.rows.length) {
            return false;
        }

        const headerCell = table.tHead.rows[table.tHead.rows.length - 1].cells[0];
        if (!headerCell) {
            return false;
        }

        if (headerCell.querySelector('input[type="checkbox"]')) {
            return true;
        }

        const rows = table.tBodies.length ? Array.from(table.tBodies[0].rows) : [];
        if (rows.some(function (row) {
            return row.cells[0] && row.cells[0].querySelector('input[type="checkbox"]');
        })) {
            return true;
        }

        return normaliseText(headerCell.textContent) === '' && (rows.length === 0 || rows.every(function (row) {
            return row.cells[0] && normaliseText(row.cells[0].textContent) === '';
        }));
    }

    function makeSelectAllCheckbox(tableLabel) {
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.className = 'form-check-input js-table-select-all';
        checkbox.setAttribute('aria-label', SELECT_ALL_TITLE + ' in ' + tableLabel);
        checkbox.title = SELECT_ALL_TITLE;
        return checkbox;
    }

    function makeRowCheckbox(rowNumber, tableLabel) {
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.className = 'form-check-input js-table-row-select';
        checkbox.setAttribute('aria-label', 'Select row ' + rowNumber + ' in ' + tableLabel);
        return checkbox;
    }

    function getTableLabel(table) {
        const explicitLabel = table.getAttribute('aria-label') || table.dataset.exportName;
        if (explicitLabel) {
            return normaliseText(explicitLabel);
        }

        const card = table.closest('.card');
        const cardHeading = card ? card.querySelector('.card-header h1, .card-header h2, .card-header h3, .card-header h4, .card-header h5, .card-header h6, .card-header .card-title') : null;
        if (cardHeading && normaliseText(cardHeading.textContent)) {
            return normaliseText(cardHeading.textContent);
        }

        const pageHeading = document.querySelector('main h1, main h2, .container h1, .container h2, h1, h2');
        return pageHeading && normaliseText(pageHeading.textContent)
            ? normaliseText(pageHeading.textContent)
            : 'table';
    }

    function prepareSelectionColumn(table) {
        if (!table.tHead || !table.tHead.rows.length || !table.tBodies.length) {
            return;
        }

        const tableLabel = getTableLabel(table);
        const reuseFirstColumn = firstColumnCanBeReused(table);
        const headerRows = Array.from(table.tHead.rows);
        const bodyRows = Array.from(table.tBodies[0].rows);

        if (reuseFirstColumn) {
            const headerCell = headerRows[headerRows.length - 1].cells[0];
            headerCell.classList.add('table-select-column');
            headerCell.dataset.export = 'false';

            let selectAll = headerCell.querySelector('input[type="checkbox"]');
            if (!selectAll) {
                selectAll = makeSelectAllCheckbox(tableLabel);
                headerCell.appendChild(selectAll);
            } else {
                selectAll.classList.add('js-table-select-all');
                selectAll.setAttribute('aria-label', SELECT_ALL_TITLE + ' in ' + tableLabel);
                selectAll.title = SELECT_ALL_TITLE;
            }

            bodyRows.forEach(function (row, index) {
                const cell = row.cells[0];
                if (!cell) {
                    return;
                }

                cell.classList.add('table-select-column');
                cell.dataset.export = 'false';
                let checkbox = cell.querySelector('input[type="checkbox"]');
                if (!checkbox) {
                    checkbox = makeRowCheckbox(index + 1, tableLabel);
                    cell.appendChild(checkbox);
                } else {
                    checkbox.classList.add('js-table-row-select');
                    checkbox.setAttribute('aria-label', 'Select row ' + (index + 1) + ' in ' + tableLabel);
                }
            });

            table.dataset.selectionColumn = '0';
            return;
        }

        headerRows.forEach(function (row, index) {
            const cell = document.createElement('th');
            cell.className = 'table-select-column';
            cell.dataset.export = 'false';
            cell.scope = 'col';
            if (index === headerRows.length - 1) {
                cell.appendChild(makeSelectAllCheckbox(tableLabel));
            }
            row.insertBefore(cell, row.firstChild);
        });

        bodyRows.forEach(function (row, index) {
            const cell = document.createElement('td');
            cell.className = 'table-select-column';
            cell.dataset.export = 'false';
            cell.appendChild(makeRowCheckbox(index + 1, tableLabel));
            row.insertBefore(cell, row.firstChild);
        });

        if (table.tFoot) {
            Array.from(table.tFoot.rows).forEach(function (row) {
                const cell = document.createElement('td');
                cell.className = 'table-select-column';
                cell.dataset.export = 'false';
                row.insertBefore(cell, row.firstChild);
            });
        }

        table.dataset.selectionColumn = '0';
        table.dataset.selectionColumnAdded = 'true';
    }

    function markNonExportColumns(table) {
        if (!table.tHead || !table.tHead.rows.length) {
            return [];
        }

        const headers = Array.from(table.tHead.rows[table.tHead.rows.length - 1].cells);
        const disabledIndexes = [];

        headers.forEach(function (header, index) {
            const text = normaliseText(header.textContent);
            const hasInteractiveControl = header.querySelector('input, button, select');
            const isSelection = header.classList.contains('table-select-column');
            const isAction = ACTION_HEADER_PATTERN.test(text) || (text === '' && !isSelection);

            if (isSelection || isAction || hasInteractiveControl) {
                header.dataset.export = 'false';
                disabledIndexes.push(index);
            }

            if (isAction) {
                header.classList.add('table-actions-column');
            }
        });

        return disabledIndexes;
    }

    function parseInitialOrder(table) {
        if (!table.dataset.tableOrder) {
            return [];
        }

        try {
            const order = JSON.parse(table.dataset.tableOrder);
            if (!Array.isArray(order)) {
                return [];
            }

            const offset = table.dataset.selectionColumnAdded === 'true' ? 1 : 0;
            return order.map(function (entry) {
                return [Number(entry[0]) + offset, entry[1]];
            });
        } catch (error) {
            return [];
        }
    }

    function parseAdditionalDisabledColumns(table) {
        if (!table.dataset.tableNonOrderable) {
            return [];
        }

        try {
            const indexes = JSON.parse(table.dataset.tableNonOrderable);
            const offset = table.dataset.selectionColumnAdded === 'true' ? 1 : 0;
            return Array.isArray(indexes) ? indexes.map(function (index) {
                return Number(index) + offset;
            }) : [];
        } catch (error) {
            return [];
        }
    }

    function getFilteredRowNodes(api, page = 'all') {
        return api.rows({ search: 'applied', order: 'current', page: page }).nodes().toArray();
    }

    function getRowCheckbox(row) {
        return row.querySelector('input.js-table-row-select');
    }

    function isRowSelected(row) {
        return getRowCheckbox(row)?.checked;
    }

    function getPageCheckboxes(api) {
        return getFilteredRowNodes(api, 'current').map(getRowCheckbox).filter(Boolean);
    }

    function updateHeaderCheckbox(selectAll, checkedCount, totalCount) {
        selectAll.checked = totalCount > 0 && checkedCount === totalCount;
        selectAll.indeterminate = checkedCount > 0 && checkedCount < totalCount;
        selectAll.disabled = totalCount === 0;
    }

    function updateSelectionUi(table, api, toolbar, fullExportControls) {
        const filteredRows = getFilteredRowNodes(api);
        const selectedCount = filteredRows.filter(isRowSelected).length;
        const selectAll = table.querySelector('thead input.js-table-select-all');
        const filteredButton = toolbar.querySelector('.js-export-filtered');
        const selectedButton = toolbar.querySelector('.js-export-selected');
        toolbar.querySelector('.js-export-filtered-count').textContent = String(filteredRows.length);
        const selectedCountElement = toolbar.querySelector('.js-export-selected-count');

        if (selectAll) {
            const checkboxes = getPageCheckboxes(api);
            const checkedCount = checkboxes.filter(function (checkbox) { return checkbox.checked; }).length;
            updateHeaderCheckbox(selectAll, checkedCount, checkboxes.length);
        }

        filteredButton.hidden = selectedCount > 0;
        selectedButton.hidden = selectedCount === 0;
        filteredButton.disabled = filteredRows.length === 0 || filteredButton.hidden;
        selectedButton.disabled = selectedCount === 0;
        selectedCountElement.textContent = String(selectedCount);
        fullExportControls.forEach(function (control) {
            control.hidden = selectedCount > 0;
        });
    }

    function cellText(cell) {
        if (cell.dataset.exportValue !== undefined) {
            return normaliseText(cell.dataset.exportValue);
        }

        const clone = cell.cloneNode(true);
        clone.querySelectorAll('script, style, input, select, textarea, button, .no-export, .fas, .far, .fab, .fa, .bx').forEach(function (element) {
            element.remove();
        });
        clone.querySelectorAll('br').forEach(function (element) {
            element.replaceWith('\n');
        });
        clone.querySelectorAll('img').forEach(function (image) {
            const replacement = image.getAttribute('alt') || image.getAttribute('title') || '';
            image.replaceWith(replacement);
        });

        clone.querySelectorAll('div, p, li').forEach(function (element) {
            element.appendChild(document.createTextNode('\n'));
        });
        return normaliseText(clone.textContent);
    }

    function csvValue(value) {
        let safeValue = String(value == null ? '' : value);
        const trimmedValue = safeValue.trim();
        const isNegativeNumber = /^-\d+(?:[.,]\d+)?$/.test(trimmedValue);
        if (/^[=+@]/.test(trimmedValue) || (trimmedValue.startsWith('-') && !isNegativeNumber)) {
            safeValue = "'" + safeValue;
        }
        return '"' + safeValue.replace(/"/g, '""') + '"';
    }

    function safeFilename(value) {
        const cleaned = normaliseText(value)
            .replace(/[^\p{L}\p{N}._-]+/gu, '_')
            .replace(/^_+|_+$/g, '')
            .slice(0, 80);
        return cleaned || 'table';
    }

    function exportRows(table, api, selectedOnly) {
        const headerRow = table.tHead.rows[table.tHead.rows.length - 1];
        const exportIndexes = Array.from(headerRow.cells).reduce(function (indexes, header, index) {
            if (header.dataset.export !== 'false') {
                indexes.push(index);
            }
            return indexes;
        }, []);

        const filteredRows = getFilteredRowNodes(api);
        const rows = selectedOnly ? filteredRows.filter(isRowSelected) : filteredRows;

        if (!rows.length || !exportIndexes.length || (!selectedOnly && filteredRows.some(isRowSelected))) {
            return;
        }

        const lineHeaders = table.dataset.exportLineHeaders
            ? JSON.parse(table.dataset.exportLineHeaders) : [];
        const onceColumns = table.dataset.exportOnceColumns
            ? JSON.parse(table.dataset.exportOnceColumns) : [];
        const headers = exportIndexes.map(function (index) {
            return cellText(headerRow.cells[index]);
        }).concat(lineHeaders);

        const csvRows = [headers.map(csvValue).join(',')];

        rows.forEach(function (row) {
            const baseValues = exportIndexes.map(function (index) {
                return row.cells[index] ? cellText(row.cells[index]) : '';
            });
            const lines = lineHeaders.length && row.dataset.exportLines
                ? JSON.parse(row.dataset.exportLines) : [];
            (lines.length ? lines : [[]]).forEach(function (line, lineIndex) {
                const values = baseValues.map(function (value, index) {
                    return lineIndex > 0 && onceColumns.includes(headers[index]) ? '' : value;
                });
                const itemValues = lineHeaders.map(function (_, index) {
                    return line[index] === undefined ? '' : line[index];
                });
                csvRows.push(values.concat(itemValues).map(csvValue).join(','));
            });
        });

        // en-CA formats as YYYY-MM-DD; always stamp exports with the Cairo date.
        const dateStamp = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Africa/Cairo', year: 'numeric', month: '2-digit', day: '2-digit'
        }).format(new Date());
        const selectionSuffix = selectedOnly ? '_selected' : '_filtered';
        const filename = safeFilename(getTableLabel(table)) + selectionSuffix + '_' + dateStamp + '.csv';
        const blob = new Blob(['\ufeff' + csvRows.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(function () { URL.revokeObjectURL(url); }, 0);
    }

    function createToolbar(table, api) {
        const toolbar = document.createElement('div');
        toolbar.className = 'table-export-toolbar d-flex flex-wrap align-items-center gap-2 mb-3';
        toolbar.innerHTML = ''
            + '<button type="button" class="btn btn-sm btn-success js-export-filtered">'
            + '<i class="fas fa-file-csv me-1" aria-hidden="true"></i>Download filtered CSV '
            + '(<span class="js-export-filtered-count">0</span> records)'
            + '</button>'
            + '<button type="button" class="btn btn-sm btn-outline-success js-export-selected" disabled>'
            + '<i class="fas fa-check-square me-1" aria-hidden="true"></i>Download selected CSV '
            + '(<span class="js-export-selected-count">0</span>)'
            + '</button>'
            + '<span class="small text-muted js-export-help"></span>';
        const hasExportLines = JSON.parse(table.dataset.exportLineHeaders || '[]').length > 0;
        toolbar.querySelector('.js-export-help').textContent = 'Checked rows stay selected across pages.'
            + (hasExportLines ? ' An order with multiple products has one CSV row per product.' : '');

        const wrapper = table.closest('.dataTables_wrapper');
        if (wrapper) {
            wrapper.insertBefore(toolbar, wrapper.firstChild);
        } else {
            table.parentNode.insertBefore(toolbar, table);
        }

        toolbar.querySelector('.js-export-filtered').addEventListener('click', function () {
            exportRows(table, api, false);
        });
        toolbar.querySelector('.js-export-selected').addEventListener('click', function () {
            exportRows(table, api, true);
        });

        return toolbar;
    }

    function bindSelection(table, api, toolbar) {
        const fullExportControls = table.id
            ? Array.from(document.querySelectorAll('[data-full-export-for]')).filter(function (control) {
                return control.dataset.fullExportFor === table.id;
            }) : [];
        const update = function () { updateSelectionUi(table, api, toolbar, fullExportControls); };
        const selectAll = table.querySelector('thead input.js-table-select-all');
        if (selectAll) {
            selectAll.addEventListener('change', function () {
                getPageCheckboxes(api).forEach(function (checkbox) {
                    checkbox.checked = selectAll.checked;
                });
                update();
            });
        }

        table.addEventListener('change', function (event) {
            if (event.target.matches('input.js-table-row-select')) {
                update();
            }
        });

        api.on('draw search', update);
        update();
    }

    function bindBulkActions(table, api) {
        const actionsId = table.dataset.tableBulkActions;
        if (!actionsId) {
            return;
        }

        const actions = document.getElementById(actionsId);
        const counts = actions?.querySelectorAll('[data-table-selection-count]');
        const selectAll = table.querySelector('thead input[type="checkbox"]');
        const update = function () {
            const checkedCount = table.querySelectorAll('tbody input.row-select:checked').length;
            if (actions) {
                actions.classList.toggle('d-none', checkedCount === 0);
                counts.forEach(function (count) { count.textContent = String(checkedCount); });
            }
            if (!api && selectAll) {
                updateHeaderCheckbox(selectAll, checkedCount, table.querySelectorAll('tbody input.row-select').length);
            }
        };

        if (api) {
            api.on('draw', update);
        } else if (selectAll) {
            selectAll.addEventListener('change', function () {
                if (table.dataset.tableToolsReady !== 'true') {
                    table.querySelectorAll('tbody input.row-select').forEach(function (checkbox) {
                        checkbox.checked = selectAll.checked;
                    });
                }
            });
        }

        table.addEventListener('change', function (event) {
            if ((api || table.dataset.tableToolsReady !== 'true')
                && (event.target === selectAll || event.target.matches('input.row-select'))) {
                update();
            }
        });
        update();
    }

    function initialiseTable(table) {
        if (table.dataset.tableToolsReady === 'true') {
            return;
        }

        prepareEmptyState(table);
        prepareSelectionColumn(table);
        const nonDataIndexes = markNonExportColumns(table);
        const nonOrderableIndexes = Array.from(new Set(
            nonDataIndexes.concat(parseAdditionalDisabledColumns(table))
        ));
        let api;
        const stateStorageKey = 'DataTables_' + (table.id || 'table') + '_' + window.location.pathname + window.location.search;

        if ($.fn.dataTable.isDataTable(table)) {
            api = $(table).DataTable();
        } else {
            const lengthMenu = [10, 25, 50, 100];
            const customPageLength = parseInt(table.dataset.tablePageLength || '', 10);
            const pageLength = customPageLength > 0 ? customPageLength : 25;
            if (!lengthMenu.includes(pageLength)) {
                lengthMenu.push(pageLength);
                lengthMenu.sort(function (a, b) { return a - b; });
            }
            api = $(table).DataTable({
                pageLength: pageLength,
                lengthMenu: lengthMenu,
                stateSave: table.dataset.tableStateSave === 'true',
                stateSaveCallback: function (settings, data) {
                    window.localStorage.setItem(stateStorageKey, JSON.stringify(data));
                },
                stateLoadCallback: function () {
                    const saved = window.localStorage.getItem(stateStorageKey);
                    if (!saved) {
                        return null;
                    }
                    try {
                        return JSON.parse(saved);
                    } catch (error) {
                        window.localStorage.removeItem(stateStorageKey);
                        return null;
                    }
                },
                order: parseInitialOrder(table),
                language: {
                    emptyTable: table.dataset.emptyMessage || 'No records found.'
                },
                columnDefs: [
                    {
                        orderable: false,
                        targets: nonOrderableIndexes
                    },
                    {
                        searchable: false,
                        targets: nonDataIndexes
                    }
                ]
            });
        }

        const toolbar = createToolbar(table, api);
        bindSelection(table, api, toolbar);
        bindBulkActions(table, api);
        table.dataset.tableToolsReady = 'true';
    }

    function init() {
        const hasDataTables = $ && $.fn && typeof $.fn.DataTable === 'function';
        document.querySelectorAll(TABLE_SELECTOR).forEach(function (table) {
            if (hasDataTables) {
                initialiseTable(table);
            } else if (table.dataset.tableBulkActions && table.dataset.nativeBulkSelectionReady !== 'true') {
                bindBulkActions(table);
                table.dataset.nativeBulkSelectionReady = 'true';
            }
        });
    }

    window.GamaaTableTools = { init: init };
})(window, document, window.jQuery);
