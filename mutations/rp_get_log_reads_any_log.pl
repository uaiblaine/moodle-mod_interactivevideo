# RP_get_log_reads_any_log: get_log reads whichever log the database returns.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $record = self::get_newest_log(
            'userid = :userid AND cmid = :cmid AND annotationid = :annotationid',~;
    $to = q~        $record = $GLOBALS['DB']->get_record_select('interactivevideo_log',
            'userid = :userid AND cmid = :cmid AND annotationid = :annotationid',~;
}
s/\Q$from\E/$to/;
