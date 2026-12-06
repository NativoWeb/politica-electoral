import { jsPDF } from 'jspdf';
import autoTable from 'jspdf-autotable';
import {
    createHistoryReportRows,
    formatHistoryReportDate,
    getHistoryReportColumns,
} from './whatsappHistoryReportData';

const getStatusSummary = (recipients) => {
    const counts = {
        enviado: 0,
        leido: 0,
        error: 0,
        pendiente: 0,
        enviando: 0,
    };

    recipients.forEach((recipient) => {
        const status = String(recipient.status ?? '').toLowerCase();
        if (Object.prototype.hasOwnProperty.call(counts, status)) {
            counts[status] += 1;
        }
    });

    return counts;
};

const formatGeneratedDate = (date) => new Intl.DateTimeFormat('es-CO', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    timeZone: 'America/Bogota',
}).format(date);

export const createHistoryPdfBlob = ({
    history,
    recipients,
    type,
    reportDate = new Date(),
}) => {
    if (!history?.date) {
        throw new Error('El historial no contiene una fecha para el reporte.');
    }

    const safeRecipients = recipients ?? [];
    const rows = createHistoryReportRows({
        history,
        recipients: safeRecipients,
        type,
    });
    const columns = getHistoryReportColumns(type);
    const summary = getStatusSummary(safeRecipients);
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
    doc.text('Historial de envíos de WhatsApp', margin, 13);
    doc.setFont('helvetica', 'normal');
    doc.setFontSize(8);
    doc.text(`Fecha del reporte: ${formatGeneratedDate(reportDate)}`, margin, 22);
    doc.text(
        `Fecha del historial consultado: ${formatHistoryReportDate(history.date)}`,
        pageWidth - margin,
        22,
        { align: 'right' }
    );

    const summaryItems = [
        { label: 'Envíos', value: history.campaigns_count ?? 0 },
        { label: 'Destinatarios', value: safeRecipients.length },
        { label: 'Enviados', value: summary.enviado },
        { label: 'Leídos', value: summary.leido },
        { label: 'Fallidos', value: summary.error },
        { label: 'Pendientes', value: summary.pendiente },
        { label: 'En curso', value: summary.enviando },
    ];
    const summaryGap = 2;
    const summaryY = 37;
    const summaryHeight = 19;
    const summaryWidth =
        (pageWidth - margin * 2 - summaryGap * (summaryItems.length - 1)) /
        summaryItems.length;

    summaryItems.forEach((item, index) => {
        const x = margin + index * (summaryWidth + summaryGap);
        doc.setFillColor(243, 247, 250);
        doc.setDrawColor(220, 228, 235);
        doc.roundedRect(x, summaryY, summaryWidth, summaryHeight, 1.5, 1.5, 'FD');
        doc.setTextColor(87, 105, 121);
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(6.5);
        doc.text(item.label.toUpperCase(), x + 2.5, summaryY + 6);
        doc.setTextColor(24, 54, 83);
        doc.setFontSize(12);
        doc.text(String(item.value), x + 2.5, summaryY + 14);
    });

    const pdfRows = rows.map((row) =>
        columns.map(({ key, date }) =>
            date ? formatHistoryReportDate(row[key]) : String(row[key] ?? '')
        )
    );
    const columnStyles = {
        0: { cellWidth: 42 },
        1: { cellWidth: 31 },
        2: { cellWidth: 25 },
    };

    if (type === 'cumpleanos') {
        columnStyles[4] = { cellWidth: 31 };
        columnStyles[5] = { cellWidth: 24 };
    } else {
        columnStyles[4] = { cellWidth: 24 };
    }

    autoTable(doc, {
        startY: 63,
        head: [columns.map(({ header }) => header)],
        body: pdfRows,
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
        columnStyles,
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
