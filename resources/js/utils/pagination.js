export function paginationLabel(label) {
    return String(label ?? '')
        .replaceAll('&laquo;', '«')
        .replaceAll('&raquo;', '»')
        .replaceAll('&lsaquo;', '‹')
        .replaceAll('&rsaquo;', '›')
        .replaceAll('&amp;', '&');
}
