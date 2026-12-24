# AU17_DEFAULTS_EDITOR_WITHOUT_DRAFT: the default end screen editor is not given its draft area.
BEGIN {
    $from = q~            'itemid' => $draftitemid,
        ];~;
    $to = q~        ];~;
}
s/\Q$from\E/$to/;
