# SC_list_copy_raw: The course list's copy button exports cells as they came (the first match is the copy button).
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~exportOptions: SpreadsheetExport.spreadsheetSafe({~;
    $to = q~exportOptions: ({~;
}
s/\Q$from\E/$to/;
