<section class="videoBlock scrollPos" style="background-image: url(<?php echo esc_url( get_sub_field('video_poster_image') ); ?>);" <?php if( get_sub_field('id')){?>id="<?php echo esc_attr( get_sub_field('id') ); ?>"<?php } ?>>
    <?php if( get_sub_field('dark_overlay') == 'yes') { ?>
        <span class="dark-overlay"></span>
    <?php } ?>
    <div class="container">
        <div class="content">
            <?php if( get_sub_field ( 'video_title' ) ) { ?>
                <div class="column title">
                    <span class="title"><?php echo esc_html( get_sub_field('video_title') ); ?></span>
                </div>
                <hr>
            <?php } ?>
            <?php if( get_sub_field ( 'video_description' ) ) { ?>
                <div class="column text">
                    <span class="text"><?php echo esc_html( get_sub_field('video_description') ); ?></span>
                </div>
            <?php } ?>
            <span class="videoLink">
                <?php if( get_sub_field('vimeo_code_popup')){ ?>
                    <a href="https://vimeo.com/<?php echo esc_attr( get_sub_field('vimeo_code_popup') ); ?>" class="image popup-vimeo">
                <?php } elseif( get_sub_field('vimeo_code') ){ ?>
                    <a href="https://vimeo.com/<?php echo esc_attr( get_sub_field('vimeo_code') ); ?>" class="image popup-vimeo">
                <?php } else { ?>
                    <a href="#" class="playBtnVideoBlock">
                <?php } ?>                
                    <span class="icon">
                        <img src="<?php echo esc_url( get_template_directory_uri() ); ?>/assets/images/play.svg" width="51" height="51" loading="lazy" decoding="async" alt="Play Icon" />
                    </span>
                    <span class="text">
                        <span><?php if( get_sub_field('video_button_text')) { ?><?php echo esc_html( get_sub_field('video_button_text') ) ?><?php } else { ?>Watch Video<?php } ?></span>
                        <span><?php echo esc_html( get_sub_field('video_duration') ) ?></span>
                    </span>
                </a>
            </span>
        </div>
    </div>
</section>
