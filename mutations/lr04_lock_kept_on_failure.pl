# LR04_lock_kept_on_failure: work that throws keeps the results lock.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        try {
            return $work();
        } finally {
            if ($lock) {
                $lock->release();
            }
        }~;
    $to = q~        $result = $work();
        if ($lock) {
            $lock->release();
        }
        return $result;~;
}
s/\Q$from\E/$to/;
