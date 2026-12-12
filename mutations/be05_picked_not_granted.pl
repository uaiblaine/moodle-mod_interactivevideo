# be05_picked_not_granted: Store a picked video without granting it to the course.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\local_bunnystream\\api::grant($guid, $coursecontext, $userid, 'picked');~;
    $to = q~~;
}
s/\Q$from\E/$to/;
