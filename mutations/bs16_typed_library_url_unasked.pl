# bs16_typed_library_url_unasked: Store a typed URL of the library without asking whether the course may use it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($guid === null) {
                return null;
            }
            $notallowed = 'bunnyupload_notyours';~;
    $to = q~            return null;~;
}
s/\Q$from\E/$to/;
