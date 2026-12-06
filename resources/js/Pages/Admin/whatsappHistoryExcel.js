import ExcelJS from 'exceljs';
import {
    createHistoryReportRows,
    formatHistoryReportDate,
    getHistoryReportColumns,
} from './whatsappHistoryReportData';

const XLSX_MIME_TYPE =
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

export const createHistoryExcelBlob = async ({ history, recipients, type }) => {
    const columns = getHistoryReportColumns(type);
    const rows = createHistoryReportRows({ history, recipients, type });
    const workbook = new ExcelJS.Workbook();
    const worksheet = workbook.addWorksheet('Historial');

    workbook.creator = 'Inteligencia Electoral';
    worksheet.views = [{ state: 'frozen', ySplit: 1, activeCell: 'A2' }];
    worksheet.addTable({
        name: 'HistorialWhatsApp',
        ref: 'A1',
        headerRow: true,
        style: {
            theme: 'TableStyleMedium2',
            showRowStripes: true,
            showColumnStripes: false,
        },
        columns: columns.map(({ header }) => ({ name: header, filterButton: true })),
        rows: rows.map((row) => columns.map(({ key }) => row[key])),
    });

    columns.forEach((column, index) => {
        const values = rows.map((row) => {
            const value = row[column.key];
            return value instanceof Date
                ? formatHistoryReportDate(value)
                : String(value ?? '');
        });
        const contentWidth = values.reduce(
            (width, value) => Math.max(width, value.length),
            column.header.length
        );
        const excelColumn = worksheet.getColumn(index + 1);

        excelColumn.width = Math.min(
            column.maxWidth,
            Math.max(column.minWidth, contentWidth + 2)
        );

        if (column.date) {
            excelColumn.numFmt = 'dd/mm/yyyy';
        }
    });

    const headerRow = worksheet.getRow(1);
    headerRow.height = 28;
    headerRow.eachCell((cell) => {
        cell.fill = {
            type: 'pattern',
            pattern: 'solid',
            fgColor: { argb: 'FF183653' },
        };
        cell.font = {
            name: 'Arial',
            size: 10,
            bold: true,
            color: { argb: 'FFFFFFFF' },
        };
        cell.alignment = { vertical: 'middle', horizontal: 'left', wrapText: true };
    });

    for (let rowNumber = 2; rowNumber <= rows.length + 1; rowNumber += 1) {
        const row = worksheet.getRow(rowNumber);
        row.height = 30;
        row.eachCell({ includeEmpty: true }, (cell) => {
            cell.fill = {
                type: 'pattern',
                pattern: 'solid',
                fgColor: {
                    argb: rowNumber % 2 === 0 ? 'FFF2F6FA' : 'FFFFFFFF',
                },
            };
            cell.font = { name: 'Arial', size: 10, color: { argb: 'FF243746' } };
            cell.alignment = { vertical: 'middle', horizontal: 'left', wrapText: true };
        });
    }

    const buffer = await workbook.xlsx.writeBuffer();
    return new Blob([buffer], { type: XLSX_MIME_TYPE });
};
