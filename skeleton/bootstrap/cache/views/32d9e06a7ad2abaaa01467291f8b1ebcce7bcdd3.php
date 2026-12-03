<?php /* Compiled from partials/links by Lyxvo View. Do not edit. */ ?>
<ul>
<?php $__loop[] = false; foreach ($links as $label => $url): $__loop[array_key_last($__loop)] = true; ?>
  <li><a href="<?php echo $__view->escape($url); ?>"><?php echo $__view->escape($label); ?></a></li>
<?php endforeach; if (!array_pop($__loop)): ?>
  <li>No links yet.</li>
<?php endif; ?>
</ul>
