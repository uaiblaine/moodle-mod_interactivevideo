# RO_save_progress_reads_any_log: save_progress reads whichever log the database returns.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$existing = self::get_newest_log(
                        'annotationid = :annotationid AND userid = :userid AND completionid = :completionid',~;
    $to = q~$existing = $DB->get_record_select('interactivevideo_log',
                        'annotationid = :annotationid AND userid = :userid AND completionid = :completionid',~;
}
s/\Q$from\E/$to/;
