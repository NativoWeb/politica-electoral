
import { jsPDF } from 'jspdf';
import autoTable from 'jspdf-autotable';

const formatDate = (value) => {
    if (!value) return '';

    const [year, month, day] = String(value).slice(0, 10).split('-');
    return `${day}/${month}/${year}`;
};

const formatGeneratedDate = (date) => new Intl.DateTimeFormat('es-CO', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    timeZone: 'America/Bogota',
}).format(date);

export const createBirthdayRangePdfBlob = ({
    results,
    from,
    to,
    reportDate = new Date(),
}) => {
    if (!from || !to) {
        throw new Error('El reporte no contiene el rango de fechas.');
    }

    const recipients = results?.recipients ?? [];
    const doc = new jsPDF({
        orientation: 'landscape',
        unit: 'mm',
        format: 'a4',
        compress: true,
    });

    const pageWidth = doc.internal.pageSize.getWidth();
    const pageHeight = doc.internal.pageSize.getHeight();
    const margin = 12;

    doc.setFillColor(24, 54, 83);
    doc.rect(0, 0, pageWidth, 30, 'F');
    doc.setTextColor(255, 255, 255);
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(16);
    doc.text('Consulta de cumpleaños por rango', margin, 13);

    doc.setFont('helvetica', 'normal');
    doc.setFontSize(8);
    doc.text(`Generado: ${formatGeneratedDate(reportDate)}`, margin, 22);
    doc.text(
        `Rango: ${formatDate(from)} al ${formatDate(to)}`,
        pageWidth - margin,
        22,
        { align: 'right' }
    );

    const summaryItems = [
        { label: 'TOTAL', value: results?.total ?? recipients.length },
        { label: 'CON REGISTRO', value: results?.with_whatsapp_record ?? 0 },
        { label: 'SIN REGISTRO', value: results?.without_whatsapp_record ?? 0 },
    ];

    const summaryGap = 3;
    const summaryY = 37;
    const summaryHeight = 19;
    const summaryWidth =
        (pageWidth - margin * 2 - summaryGap * 2) / summaryItems.length;

    summaryItems.forEach((item, index) => {
        const x = margin + index * (summaryWidth + summaryGap);

        doc.setFillColor(243, 247, 250);
        doc.setDrawColor(220, 228, 235);
        doc.roundedRect(x, summaryY, summaryWidth, summaryHeight, 1.5, 1.5, 'FD');

        doc.setTextColor(87, 105, 121);
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(7);
        doc.text(item.label, x + 3, summaryY + 6);

        doc.setTextColor(24, 54, 83);
        doc.setFontSize(12);
        doc.text(String(item.value), x + 3, summaryY + 14);
    });

    if (results?.truncated) {
        doc.setTextColor(180, 83, 9);
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(8);
        doc.text(
            `Lista incompleta: se muestran ${recipients.length} de ${results.total} cumpleaños. Acorta el rango para ver el resto.`,
            margin,
            60
        );
    }

    const columns = [
        'Nombre',
        'Tipo',
        'Cargo',
        'Partido',
        'Municipio',
        'Celular',
        'Fecha de nacimiento',
        'Fecha de cumpleaños',
        'Registro de WhatsApp',
    ];

    const rows = recipients.map((recipient) => [
        String(recipient.name ?? ''),
        String(recipient.tipo ?? ''),
        String(recipient.cargo ?? ''),
        String(recipient.partido ?? ''),
        String(recipient.municipio ?? ''),
        recipient.phone ? String(recipient.phone) : 'Sin celular registrado',
        formatDate(recipient.birth_date),
        formatDate(recipient.birthday_date),
        recipient.whatsapp_record
            ? 'Con registro de envío'
            : 'Sin registro de envío',
    ]);

    autoTable(doc, {
        startY: 63,
        head: [columns],
        body: rows,
        theme: 'grid',
        margin: { left: margin, right: margin, top: 63, bottom: 14 },
        styles: {
            font: 'helvetica',
            fontSize: 7.5,
            cellPadding: 2,
            overflow: 'linebreak',
            valign: 'middle',
            textColor: [36, 55, 70],
            lineColor: [220, 228, 235],
            lineWidth: 0.1,
        },
        headStyles: {
            fillColor: [24, 54, 83],
            textColor: [255, 255, 255],
            fontStyle: 'bold',
            halign: 'left',
        },
        alternateRowStyles: { fillColor: [243, 247, 250] },
        columnStyles: {
            0: { cellWidth: 38 },
            1: { cellWidth: 22 },
            2: { cellWidth: 27 },
            3: { cellWidth: 27 },
            4: { cellWidth: 24 },
            5: { cellWidth: 27 },
            6: { cellWidth: 28 },
            7: { cellWidth: 28 },
            8: { cellWidth: 28 },
        },
        showHead: 'everyPage',
        rowPageBreak: 'avoid',
    });

    const pageCount = doc.internal.getNumberOfPages();

    for (let pageNumber = 1; pageNumber <= pageCount; pageNumber += 1) {
        doc.setPage(pageNumber);
        doc.setFont('helvetica', 'normal');
        doc.setFontSize(7);
        doc.setTextColor(105, 117, 128);
        doc.text(
            `Página ${pageNumber} de ${pageCount}`,
            pageWidth - margin,
            pageHeight - 7,
            { align: 'right' }
        );
    }

    return doc.output('blob');
};