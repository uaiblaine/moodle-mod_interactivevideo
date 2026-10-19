# RTL_endpoint_streams_above_max: the endpoint streams a population above reportexportsyncmax.
BEGIN {
    $from = q~throw new moodle_exception('reportexportinpage', 'mod_interactivevideo', '', report_export::sync_max());~;
    $to = q~~;
}
s/\Q$from\E/$to/;
