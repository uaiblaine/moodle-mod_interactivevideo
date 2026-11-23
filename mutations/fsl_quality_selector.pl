# FSL_QUALITY_SELECTOR: the player puts the quality a player reports into a selector again.
BEGIN {
    $from = q~                    $('.changequality').filter((_, el) => el.getAttribute('data-quality') === quality)
                        .find('i').addClass('bi-check');~;
    $to = q~                    $(`.changequality[data-quality="${quality}"]`).find('i').addClass('bi-check');~;
}
s/\Q$from\E/$to/;
