# RN_save_log_reads_any_log: save_log's replace reads whichever log the database returns.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                        return self::get_newest_log(
                            'userid = :userid AND annotationid = :annotationid',
                            ['userid' => $userid, 'annotationid' => $annotationid]
                        );~;
    $to = q~                        return $GLOBALS['DB']->get_record(
                            'interactivevideo_log',
                            ['userid' => $userid, 'annotationid' => $annotationid]
                        );~;
}
s/\Q$from\E/$to/;
