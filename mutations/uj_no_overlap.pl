# UJ_no_overlap: The period starts exactly at the last run.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~max(0, $lastrun - self::WATERMARK_OVERLAP)~;
    $to = q~$lastrun~;
}
s/\Q$from\E/$to/;
