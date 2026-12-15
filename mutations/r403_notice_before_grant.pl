# r403_notice_before_grant: Read the removal of a video the course was not given, instead of the grant notice.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!self::is_granted($guid, $courseid)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
