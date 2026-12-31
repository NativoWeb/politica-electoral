
import ExcelJS from 'exceljs';
import { neutralizeSpreadsheetText } from './whatsappBirthdayRangeRules';

const XLSX_MIME_TYPE =
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

const formatDate = (value) => {
    if (!value) return '';

    const [year, month, day] = String(value).slice(0, 10).split('-');
    return `${day}/${month}/${year}`;
};

export const createBirthdayRangeExcelBlob = async ({
    results,
    from,
    to,
}) => {
    if (!from || !to) {
        throw new Error('El reporte no contiene el rango de fechas.');
    }

    const recipients = results?.recipients ?? [];
    const workbook = new ExcelJS.Workbook();
    const worksheet = workbook.addWorksheet('Cumpleaños por rango');

    workbook.creator = 'Inteligencia Electoral';
    workbook.subject = `Cumpleaños del ${formatDate(from)} al ${formatDate(to)}`;

    worksheet.mergeCells('A1:I1');
    worksheet.getCell('A1').value = 'CONSULTA DE CUMPLEAÑOS POR RANGO';
    worksheet.getCell('A1').font = {
        name: 'Arial',
        size: 14,
        bold: true,
        color: { argb: 'FFFFFFFF' },
    };
    worksheet.getCell('A1').fill = {
        type: 'pattern',
        pattern: 'solid',
        fgColor: { argb: 'FF183653' },
    };
    worksheet.getCell('A1').alignment = {
        vertical: 'middle',
        horizontal: 'center',
    };
    worksheet.getRow(1).height = 30;

    worksheet.mergeCells('A2:I2');
    worksheet.getCell('A2').value =
        `Rango consultado: ${formatDate(from)} al ${formatDate(to)}`;
    worksheet.getCell('A2').font = {
        name: 'Arial',
        size: 10,
        italic: true,
        color: { argb: 'FF56697A' },
    };

    if (results?.truncated) {
        worksheet.mergeCells('A3:I3');
        worksheet.getCell('A3').value =
            `Lista incompleta: se muestran ${recipients.length} de ${results.total} cumpleaños. Acorta el rango para ver el resto.`;
        worksheet.getCell('A3').font = {
            name: 'Arial',
            size: 10,
            bold: true,
            color: { argb: 'FFB45309' },
        };
    }

    worksheet.getCell('A4').value = 'Total';
    worksheet.getCell('B4').value = results?.total ?? recipients.length;
    worksheet.getCell('C4').value = 'Con registro de envío';
    worksheet.getCell('D4').value = results?.with_whatsapp_record ?? 0;
    worksheet.getCell('E4').value = 'Sin registro de envío';
    worksheet.getCell('F4').value = results?.without_whatsapp_record ?? 0;

    worksheet.getRow(4).eachCell((cell) => {
        cell.font = {
            name: 'Arial',
            size: 10,
            bold: true,
            color: { argb: 'FF183653' },
        };
        cell.alignment = {
            vertical: 'middle',
            horizontal: 'center',
            wrapText: true,
        };
    });
    worksheet.getRow(4).height = 30;

    const columns = [
        { header: 'Nombre', key: 'name', width: 35 },
        { header: 'Tipo', key: 'tipo', width: 20 },
        { header: 'Cargo', key: 'cargo', width: 25 },
        { header: 'Partido', key: 'partido', width: 25 },
        { header: 'Municipio', key: 'municipio', width: 25 },
        { header: 'Celular', key: 'phone', width: 24 },
        { header: 'Fecha de nacimiento', key: 'birth_date', width: 22 },
        { header: 'Fecha de cumpleaños', key: 'birthday_date', width: 22 },
        { header: 'Registro de WhatsApp', key: 'whatsapp_record', width: 28 },
    ];

    worksheet.addTable({
        name: 'CumpleanosPorRango',
        ref: 'A6',
        headerRow: true,
        style: {
            theme: 'TableStyleMedium2',
            showRowStripes: true,
            showColumnStripes: false,
        },
        columns: columns.map(({ header }) => ({
            name: header,
            filterButton: true,
        })),
        rows: recipients.map((recipient) => [
            neutralizeSpreadsheetText(recipient.name),
            neutralizeSpreadsheetText(recipient.tipo || ''),
            neutralizeSpreadsheetText(recipient.cargo || ''),
            neutralizeSpreadsheetText(recipient.partido || ''),
            neutralizeSpreadsheetText(recipient.municipio || ''),
            recipient.phone ? neutralizeSpreadsheetText(recipient.phone) : 'Sin celular registrado',
            formatDate(recipient.birth_date),
            formatDate(recipient.birthday_date),
            recipient.whatsapp_record
                ? 'Con registro de envío'
                : 'Sin registro de envío',
        ]),
    });

    columns.forEach((column, index) => {
        worksheet.getColumn(index + 1).width = column.width;
    });

    const headerRow = worksheet.getRow(6);
    headerRow.height = 28;
    headerRow.eachCell((cell) => {
        cell.font = {
            name: 'Arial',
            size: 10,
            bold: true,
            color: { argb: 'FFFFFFFF' },
        };
        cell.alignment = {
            vertical: 'middle',
            horizontal: 'left',
            wrapText: true,
        };
    });

    for (let rowNumber = 7; rowNumber <= recipients.length + 6; rowNumber += 1) {
        const row = worksheet.getRow(rowNumber);
        row.height = 25;
        row.eachCell({ includeEmpty: true }, (cell) => {
            cell.font = {
                name: 'Arial',
                size: 10,
                color: { argb: 'FF243746' },
            };
            cell.alignment = {
                vertical: 'middle',
                horizontal: 'left',
                wrapText: true,
            };
        });
    }

    worksheet.views = [{ state: 'frozen', ySplit: 6, activeCell: 'A7' }];

    const buffer = await workbook.xlsx.writeBuffer();
    return new Blob([buffer], { type: XLSX_MIME_TYPE });
};