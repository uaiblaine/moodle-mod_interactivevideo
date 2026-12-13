# bf03_typed_ignores_source: Take a typed library address while Bunny Stream is out of the video sources.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!self::listed_as_source()) {
            return 'bunnylibrary_sourceoff';
        }
        if (self::is_users_upload_in_course~;
    $to = q~        if (self::is_users_upload_in_course~;
}
s/\Q$from\E/$to/;
