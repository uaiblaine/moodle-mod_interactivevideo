# RTW_client_no_bom: the CSV carries no byte order mark.
BEGIN {
    $from = q~this.parts = ['\uFEFF' + csvLine(columns)];~;
    $to = q~this.parts = [csvLine(columns)];~;
}
s/\Q$from\E/$to/;
