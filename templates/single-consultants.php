<?php
/**
 * Consultant profiles use the same fields as Executive Advisor profiles
 * (introduction, about_advisor, resources, partner_type), but no template
 * existed for this post type, so every /consultant-slug/ page rendered an
 * empty main area. Reuse the advisor template.
 */
get_template_part( 'templates/single-partners' );
