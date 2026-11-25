<?php
/**
 * The "recommended picture size" note shown under every image upload in the admin panel.
 * Echo it straight after the file input; admin.js reads its data attributes and warns as soon as a chosen
 * picture is too small (or too big for the screen's file limit).
 *
 *   <?php echo imageSizeGuide(1200, 750, 800, 500, 'News card, wide 16:10'); ?>
 */
function imageSizeGuide($recW, $recH, $minW, $minH, $where, $note = '', $maxMb = 0) {
    $html = '<small class="size-guide" data-min-w="' . (int) $minW . '" data-min-h="' . (int) $minH . '"' . ($maxMb ? ' data-max-mb="' . (int) $maxMb . '"' : '') . '>'
        . '<i class="fas fa-ruler-combined" aria-hidden="true"></i> '
        . '<strong>Recommended size: ' . (int) $recW . ' &times; ' . (int) $recH . ' px</strong> (' . htmlspecialchars($where) . '). '
        . 'Minimum ' . (int) $minW . ' &times; ' . (int) $minH . ' px. JPG, PNG or WebP'
        . ($maxMb ? ', up to ' . (int) $maxMb . ' MB' : '') . '. '
        . ($note !== '' ? htmlspecialchars($note) . ' ' : '')
        . 'Larger pictures are resized and compressed automatically.'
        . '</small>';
    return $html;
}
