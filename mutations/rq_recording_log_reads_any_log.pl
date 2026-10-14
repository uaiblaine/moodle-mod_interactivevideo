# RQ_recording_log_reads_any_log: The recording upload reuses whichever log the database returns.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    return self::get_newest_log(
                        'userid = :userid AND annotationid = :annotationid',
                        ['userid' => $userid, 'annotationid' => $itemid]~;
    $to = q~                    return $GLOBALS['DB']->get_record_select('interactivevideo_log',
                        'userid = :userid AND annotationid = :annotationid',
                        ['userid' => $userid, 'annotationid' => $itemid]~;
}
s/\Q$from\E/$to/;
