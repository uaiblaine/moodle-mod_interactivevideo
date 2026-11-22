# VN_resume_own_pass_only: A cursor resumes its own pass and none after it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$passes = array_slice($passes, $at);~;
    $to = q~$passes = [$passes[$at]];~;
}
s/\Q$from\E/$to/;
