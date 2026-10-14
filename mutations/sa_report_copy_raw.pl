# SA_report_copy_raw: The report's copy button exports cells as they came (the first match is the copy button).
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~exportOptions: spreadsheetSafe(exportOptions)~;
    $to = q~exportOptions: exportOptions~;
}
s/\Q$from\E/$to/;
