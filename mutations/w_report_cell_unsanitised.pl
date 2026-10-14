# W_report_cell_unsanitised: Return a content type's cell markup to DataTables as it came.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                        return sanitiseReportHtml(res);~;
    $to = q~                        return res;~;
}
s/\Q$from\E/$to/;
