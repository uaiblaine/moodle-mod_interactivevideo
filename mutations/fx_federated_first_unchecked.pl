# FX_federated_first_unchecked: the first URL of a federated fetch is not checked.
BEGIN {
    $from = q~        if (!self::url_is_fetchable($url)) {
            return '';
        }

        return self::request($url);~;
    $to = q~        return self::request($url);~;
}
s/\Q$from\E/$to/;
