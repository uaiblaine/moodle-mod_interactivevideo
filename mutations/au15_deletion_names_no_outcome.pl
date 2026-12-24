# AU15_DELETION_NAMES_NO_OUTCOME: deleting an interaction does not say which outcomes it fed.
BEGIN {
    $from = q~                (int) $item->annotationid,
                $unlinked
~;
    $to = q~                (int) $item->annotationid
~;
}
s/\Q$from\E/$to/;
