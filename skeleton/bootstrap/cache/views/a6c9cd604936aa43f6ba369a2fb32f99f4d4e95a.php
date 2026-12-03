<?php /* Compiled from home by Lyxvo View. Do not edit. */ ?>
<?php $__view->extend('layouts/app'); ?>

<?php $__view->startBlock('title'); ?><?php echo $__view->escape($title); ?><?php $__view->endBlock(false); ?>

<?php $__view->startBlock('content'); ?>
  <h1><?php echo $__view->escape($title); ?></h1>
  <p>Edit <code>resources/views/home.lyxvo</code> to change this page.</p>
  <?php echo $__view->include('partials/links', ['links' => $links]); ?>
<?php $__view->endBlock(false); ?>
