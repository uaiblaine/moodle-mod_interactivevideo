# AU64_OLDER_PACKAGE_AS_WRITTEN: a package of an older version keeps its escaping.
BEGIN {
    $from = q~json_decode(str_replace(['&lt;', '&gt;'], ['<', '>'], $json))~;
    $to = q~json_decode($json)~;
}
s/\Q$from\E/$to/;
