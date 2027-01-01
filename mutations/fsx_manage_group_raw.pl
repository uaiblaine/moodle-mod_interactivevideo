# FSX_manage_group_raw: The manage table groups its rows on the raw section name, written as HTML.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~dataSrc: (row) => escapeHtml(plainText(row.sectionname)),~;
    $to = q~dataSrc: 'sectionname',~;
}
s/\Q$from\E/$to/;
