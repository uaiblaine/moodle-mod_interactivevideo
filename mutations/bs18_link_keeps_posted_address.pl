# bs18_link_keeps_posted_address: Store the form's upload under its posted URL field.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $data->videourl = self::upload_url($guid);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
