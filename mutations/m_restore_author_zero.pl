# M_restore_author_zero: Write an unmapped author as 0 again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return $this->task->is_samesite() && $olduserid ? (int) $olduserid : (int) $this->task->get_userid();~;
    $to = q~        return 0;~;
}
s/\Q$from\E/$to/;
