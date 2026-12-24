# AU63_TAGS_DO_NOT_TELL: a package with tags in it is taken for one of an older version.
BEGIN {
    $from = q~ && strpbrk($json, '<>') === false~;
    $to = q~~;
}
s/\Q$from\E/$to/;
