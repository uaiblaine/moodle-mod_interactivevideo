# UMF_grader_ruled: record_graded_completion() asks for the rule too.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $cm,
            $replace
        );~;
    $to = q~            $cm,
            $replace,
            true,
            true
        );~;
}
s/\Q$from\E/$to/;
