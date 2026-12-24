# AU16_QUICK_EDITOR_WITHOUT_DRAFT: the end screen editor is not given its draft area.
BEGIN {
    $from = q~                $texts->endscreentext
            ),
            'format' => FORMAT_HTML,
            'itemid' => $draftitemid,
~;
    $to = q~                $texts->endscreentext
            ),
~;
}
s/\Q$from\E/$to/;
