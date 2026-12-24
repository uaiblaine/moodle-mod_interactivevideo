# AU71_EXPORT_WITHOUT_VERSION: an export does not say how it was written.
BEGIN {
    $from = q~, packversion: 2~;
    $to = q~~;
}
s/\Q$from\E/$to/;
