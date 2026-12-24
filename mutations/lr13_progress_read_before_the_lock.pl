# LR13_progress_read_before_the_lock: the stored progress is read and then waited over.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~        return self::serialise('interactivevideo', $instanceid, $userid, function () use (
~;
    $to0 = q~        $progress = self::progress($instanceid, $userid);
        return self::serialise('interactivevideo', $instanceid, $userid, function () use (
            $progress,
~;
    $from1 = q~            $progress = self::progress($instanceid, $userid);
            [$details~;
    $to1 = q~            [$details~;
}
s/\Q$from0\E/$to0/;
s/\Q$from1\E/$to1/;
