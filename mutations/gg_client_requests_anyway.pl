# GG_client_requests_anyway: in server mode the report still requests every row up front, which ajax.php refuses.
BEGIN {
    $from = q~const getReportData = serverMode ? $.Deferred().resolve([]).promise() : requestAllRows();~;
    $to = q~const getReportData = requestAllRows();~;
}
s/\Q$from\E/$to/;
