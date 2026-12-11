# bs17_upload_address_from_post: Save an upload under the address the caller posted.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $moduleinstance->videourl = self::upload_url($posted);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
