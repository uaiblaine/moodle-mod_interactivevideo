# FX_hop_shape_unchecked: a redirect hop is checked only when an allow list exists.
BEGIN {
    $from = q~$allowedhosts === null ? self::url_is_fetchable($url) : self::url_is_allowed($url, $allowedhosts)~;
    $to = q~$allowedhosts === null ? true : self::url_is_allowed($url, $allowedhosts)~;
}
s/\Q$from\E/$to/;
