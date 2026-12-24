# AU43_PROVIDERS_NOT_DECLARED: the privacy registry leaves the video providers out.
BEGIN {
    $from = q~add_external_location_link('videoproviders'~;
    $to = q~add_external_location_link('others'~;
}
s/\Q$from\E/$to/;
