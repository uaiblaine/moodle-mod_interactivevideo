# IA12_REPORT_DOES_NOT_WAIT: The report shows a deletion before the server answered.
BEGIN {
    $from = q~if (!await module.deleteCompletionData(~;
    $to = q~if (!module.deleteCompletionData(~;
}
s/\Q$from\E/$to/;
