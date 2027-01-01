# GIJ_clear_stamps_timecompleted: clearing an interaction stamps the completion instant of a row that reads complete without one.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if (!$iscomplete) {
                $completion->timecompleted = 0;
            }
            self::write_owned~;
    $to = q~            if (!$iscomplete) {
                $completion->timecompleted = 0;
            } else if (empty($completion->timecompleted)) {
                $completion->timecompleted = time();
            }
            self::write_owned~;
}
s/\Q$from\E/$to/;
