# FS_REASON_NOT_RECORDED: a failed version check is recorded without the error it failed with.
BEGIN {
    $from = q~            return ['reason' => $e->errorcode] + $answer;~;
    $to = q~            return $answer;~;
}
s/\Q$from\E/$to/;
