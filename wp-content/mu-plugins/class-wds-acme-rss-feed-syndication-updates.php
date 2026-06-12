<?php
/**
 * Updates for the syndication feed.
 */

/**
 * Class for adding information to the RSS feed.
 */
class WDS_Acme_RSS_Feed_Syndication_Updates {
	/**
	 * Holds a single instance of this class
	 *
	 * @var null
	 */
	protected static $instance = null;

	/**
	 * Returns a single instance of this class.
	 *
	 * @return WDS_RR_Redirect_Old_Race_Instances Instance of this class.
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self;
		}

		return self::$instance;
	}

	/**
	 * Class constructor
	 */
	protected function __construct() {
		// Initialize hooks.
		$this->hooks();
	}

	/**
	 * Initialize any hooks.
	 *
	 * @return void
	 */
	protected function hooks() {
		// Add namespaces to the feed.
		add_action( 'rss2_ns', array( $this, 'add_namespaces' ), 10 );

		// Add images to the RSS feed.
		add_action( 'rss2_item', array( $this, 'add_images_to_feed' ), 10 );

		// Add dates to the RSS feed.
		// add_action( 'rss2_item', array( $this, 'add_dates_to_feed' ), 5 );

		add_action( 'init', array( $this, 'setup_yahoo_feed_compliance' ), 20 );
	}

	/**
	 * Register feed filters for Yahoo Sports syndication.
	 *
	 * @return void
	 */
	public function setup_yahoo_feed_compliance() {
		remove_filter( 'the_excerpt_rss', 'wds_acme_featured_post_thumb_in_feeds' );
		remove_filter( 'the_content_feed', 'wds_acme_featured_post_thumb_in_feeds' );

		add_filter( 'the_excerpt_rss', array( $this, 'plain_text_feed_description' ), 999 );
		add_filter( 'the_content_feed', array( $this, 'prepend_featured_image_to_feed' ), 10 );
		add_filter( 'the_content_feed', array( $this, 'transform_feed_images' ), 20 );

		add_filter( 'comments_open', array( $this, 'disable_feed_comments_open' ), 10, 2 );
		add_filter( 'pings_open', array( $this, 'disable_feed_pings_open' ), 10, 2 );
		add_filter( 'get_comments_number', array( $this, 'disable_feed_comments_number' ), 10, 2 );
	}

	/**
	 * Strip HTML from the RSS description.
	 *
	 * @param string $excerpt The feed excerpt.
	 * @return string
	 */
	public function plain_text_feed_description( $excerpt ) {
		if ( function_exists( 'wds_acme_has_custom_excerpt' ) && wds_acme_has_custom_excerpt() ) {
			$excerpt = wds_acme_the_custom_excerpt( true, false );
		} else {
			$excerpt = wp_strip_all_tags( $excerpt );
		}

		return wp_trim_words( $excerpt, 55, '...' );
	}

	/**
	 * Prepend featured image to feed content.
	 *
	 * @param string $content The feed content.
	 * @return string
	 */
	public function prepend_featured_image_to_feed( $content ) {
		global $post;

		if ( ! isset( $post->ID ) || ! has_post_thumbnail( $post->ID ) ) {
			return $content;
		}

		$thumb_id = get_post_thumbnail_id( $post->ID );
		$caption  = get_the_post_thumbnail_caption( $post->ID );

		if ( empty( $caption ) ) {
			$caption = get_post_meta( $thumb_id, '_wp_attachment_image_alt', true );
		}

		$figure = $this->build_feed_figure( $thumb_id, '', $caption );

		if ( empty( $figure ) ) {
			return $content;
		}

		return $figure . $content;
	}

	/**
	 * Convert inline images to figure markup.
	 *
	 * @param string $content The feed content.
	 * @return string
	 */
	public function transform_feed_images( $content ) {
		if ( empty( trim( $content ) ) || false === strpos( $content, '<img' ) ) {
			return $content;
		}

		libxml_use_internal_errors( true );

		$doc = new DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8" ?><div id="wds-feed-content">' . $content . '</div>' );

		$wrapper = $doc->getElementById( 'wds-feed-content' );

		if ( ! $wrapper ) {
			return $content;
		}

		$images    = $wrapper->getElementsByTagName( 'img' );
		$img_nodes = array();

		foreach ( $images as $img ) {
			$img_nodes[] = $img;
		}

		foreach ( $img_nodes as $img ) {
			$src = $img->getAttribute( 'src' );

			if ( empty( $src ) ) {
				continue;
			}

			$attachment_id     = $this->get_attachment_id( $src );
			$fallback_caption  = $this->get_image_caption_from_node( $img );
			$figure_html       = $this->build_feed_figure( $attachment_id, $src, $fallback_caption );

			if ( empty( $figure_html ) ) {
				continue;
			}

			$replace_node = $this->get_image_replacement_node( $img );
			$new_node     = $this->html_to_node( $doc, $figure_html );

			if ( ! $new_node ) {
				continue;
			}

			$replace_node->parentNode->replaceChild( $new_node, $replace_node );
		}

		return $this->get_inner_html( $wrapper );
	}

	/**
	 * Build figcaption from attachment metadata.
	 *
	 * @param int    $attachment_id    Attachment post ID.
	 * @param string $fallback_caption Fallback caption text.
	 * @return string
	 */
	protected function build_figcaption( $attachment_id, $fallback_caption = '' ) {
		$caption = '';

		if ( $attachment_id ) {
			$caption = wp_get_attachment_caption( $attachment_id );
		}

		if ( empty( $caption ) && ! empty( $fallback_caption ) ) {
			$caption = wp_strip_all_tags( $fallback_caption );
		}

		$parts = array();

		if ( ! empty( $caption ) ) {
			$parts[] = $caption;
		}

		if ( $attachment_id && function_exists( 'get_field' ) ) {
			$credit = get_field( 'licensor_name', $attachment_id );

			if ( ! empty( $credit ) && false === stripos( $caption, $credit ) ) {
				$parts[] = sprintf( 'Credit: %s', $credit );
			}
		}

		return implode( ' ', $parts );
	}

	/**
	 * Get caption from image markup.
	 *
	 * @param DOMElement $img Image element.
	 * @return string
	 */
	protected function get_image_caption_from_node( DOMElement $img ) {
		$container = $this->get_image_replacement_node( $img );

		if ( $container instanceof DOMElement ) {
			$tag = strtolower( $container->tagName );

			if ( 'figure' === $tag ) {
				$figcaptions = $container->getElementsByTagName( 'figcaption' );

				foreach ( $figcaptions as $figcaption ) {
					$text = trim( $figcaption->textContent );

					if ( ! empty( $text ) ) {
						return $text;
					}
				}
			}

			if ( 'div' === $tag && false !== strpos( $container->getAttribute( 'class' ), 'wp-caption' ) ) {
				$paragraphs = $container->getElementsByTagName( 'p' );

				foreach ( $paragraphs as $paragraph ) {
					if ( false !== strpos( $paragraph->getAttribute( 'class' ), 'wp-caption-text' ) ) {
						$text = trim( $paragraph->textContent );

						if ( ! empty( $text ) ) {
							return $text;
						}
					}
				}
			}
		}

		$alt = trim( $img->getAttribute( 'alt' ) );

		return ! empty( $alt ) ? $alt : '';
	}

	/**
	 * Build figure/img/figcaption markup for a feed image.
	 *
	 * @param int    $attachment_id    Attachment post ID.
	 * @param string $src_url          Image URL.
	 * @param string $fallback_caption Fallback caption text.
	 * @return string
	 */
	protected function build_feed_figure( $attachment_id, $src_url = '', $fallback_caption = '' ) {
		$alt        = '';
		$figcaption = '';

		if ( $attachment_id ) {
			$image = wp_get_attachment_image_src( $attachment_id, 'full' );

			if ( empty( $image[0] ) ) {
				return '';
			}

			$src_url    = $image[0];
			$alt        = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
			$figcaption = $this->build_figcaption( $attachment_id, $fallback_caption );
		} elseif ( ! empty( $fallback_caption ) ) {
			$figcaption = wp_strip_all_tags( $fallback_caption );
		}

		if ( empty( $alt ) && ! empty( $figcaption ) ) {
			$alt = $figcaption;
		}

		if ( empty( $src_url ) ) {
			return '';
		}

		$html  = '<figure>';
		$html .= sprintf(
			'<img src="%s" alt="%s" />',
			esc_url( $src_url ),
			esc_attr( $alt )
		);
		$html .= sprintf(
			'<figcaption>%s</figcaption>',
			esc_html( $figcaption )
		);
		$html .= '</figure>';

		return $html;
	}

	/**
	 * Get the outermost image node to replace.
	 *
	 * @param DOMElement $img Image element.
	 * @return DOMElement
	 */
	protected function get_image_replacement_node( DOMElement $img ) {
		$node = $img;

		while ( $node->parentNode && XML_ELEMENT_NODE === $node->parentNode->nodeType ) {
			$parent = $node->parentNode;

			if ( 'wds-feed-content' === $parent->getAttribute( 'id' ) ) {
				return $node;
			}

			$tag   = strtolower( $parent->tagName );
			$class = $parent->getAttribute( 'class' );

			if ( 'figure' === $tag || ( 'div' === $tag && false !== strpos( $class, 'wp-caption' ) ) ) {
				return $parent;
			}

			$node = $parent;
		}

		return $img;
	}

	/**
	 * Import an HTML fragment into a DOMDocument.
	 *
	 * @param DOMDocument $doc  Target document.
	 * @param string      $html HTML fragment.
	 * @return DOMNode|null
	 */
	protected function html_to_node( DOMDocument $doc, $html ) {
		$temp = new DOMDocument();
		libxml_use_internal_errors( true );
		$temp->loadHTML( '<?xml encoding="utf-8" ?><div id="wds-feed-temp">' . $html . '</div>' );

		$temp_wrapper = $temp->getElementById( 'wds-feed-temp' );

		if ( ! $temp_wrapper || ! $temp_wrapper->firstChild ) {
			return null;
		}

		return $doc->importNode( $temp_wrapper->firstChild, true );
	}

	/**
	 * Get the inner HTML for a DOM node.
	 *
	 * @param DOMNode $node Parent node.
	 * @return string
	 */
	protected function get_inner_html( DOMNode $node ) {
		$html = '';

		foreach ( $node->childNodes as $child ) {
			$html .= $node->ownerDocument->saveHTML( $child );
		}

		return $html;
	}

	/**
	 * Disable comments on feeds.
	 *
	 * @param bool $open    Whether comments are open.
	 * @param int  $post_id Post ID.
	 * @return bool
	 */
	public function disable_feed_comments_open( $open, $post_id ) {
		unset( $post_id );

		return is_feed() ? false : $open;
	}

	/**
	 * Disable pings on feeds.
	 *
	 * @param bool $open    Whether pings are open.
	 * @param int  $post_id Post ID.
	 * @return bool
	 */
	public function disable_feed_pings_open( $open, $post_id ) {
		unset( $post_id );

		return is_feed() ? false : $open;
	}

	/**
	 * Return zero comments on feeds.
	 *
	 * @param int|string $count   Comment count.
	 * @param int        $post_id Post ID.
	 * @return int|string
	 */
	public function disable_feed_comments_number( $count, $post_id ) {
		unset( $post_id );

		return is_feed() ? 0 : $count;
	}

	/**
	 * Add custom namespaces to the feed.
	 *
	 * @return  void
	 */
	public function add_namespaces() {
		?>
		xmlns:media="http://search.yahoo.com/mrss/"
		<?php
	}

	/**
	 * Parse images out of post_content and add them to the feed.
	 *
	 * @return void
	 */
	public function add_images_to_feed() {
		// Fetch images in the post.
		$images = $this->get_images( get_the_ID() );

		// Bail early if no images.
		if ( empty( $images ) ) {
			return;
		}

		// Loop through images and add to the feed.
		foreach ( (array) $images as $image ) :
			// Try to find the post_id for the image.
			$image_id = $this->get_attachment_id( $image );

			/**
			 * Getting the full sized image
			 */
			$image = wp_get_attachment_image_src( $image_id, 'full' );
			if ( isset( $image[0] ) && ! empty( $image[0] ) ) {
				$image = $image[0];
			} else {
				continue;
			}

			// Skip if no attachment ID is found.
			if ( empty( $image_id ) ) {
				continue;
			}

			// Syndication rights and licensor information.
			$has_syndication_rights = get_field( 'has_syndication_rights', $image_id );
			$licensor_id 			= get_field( 'licensor_id', $image_id );
			$licensor_name 			= get_field( 'licensor_name', $image_id );

			// Default back to having syndication rights if no licensor information is added.
			if ( empty( $licensor_id ) && empty( $licensor_name ) ) {
				$has_syndication_rights = true;
			}

			// Set the field value for syndication rights.
			$syndication_rights = $has_syndication_rights ? 1 : 0;
			?>
			<!--Use the Media Tag to add images-->
			<media:content url="<?php echo esc_url( $image ); ?>">
				<media:title><?php echo get_the_title( $image_id ); ?></media:title>

				<media:text><?php echo esc_html( get_post_meta( $image_id, '_wp_attachment_image_alt', true ) ); ?></media:text>
				
			</media:content>
			<?php
		endforeach;
	}

	/**
	 * Retrieves images from the post.
	 *
	 * @param  int $post_id The ID of the post to get images for.
	 * @return array        Array of images for the post.
	 */
	protected function get_images( $post_id ) {
		// Holds all images for the post.
		$images = array();

		// Fetch images from post_content.
		$content_images = $this->get_images_from_content( $post_id );

		// Get the featured images for the post.
		$featured_images = $this->get_featured_images_for_post( $post_id );

		// Combine all images for the post.
		$all_images = array_merge( $images, $content_images, $featured_images );

		// Returns only the unique images for the post.
		return array_unique( $all_images );
	}
	/**
	 * Gets the featued image for a post.
	 *
	 * @param int $post_id The ID of the post to retrieve images from post content for.
	 * @return array Images featured in the post.
	 */
	protected function get_featured_images_for_post( $post_id ) {
		// Holds the URLs for featured images in the post.
		$images = array();

		// Get the featured thumbnail.
		$featured_image = wp_get_attachment_image_src( get_post_thumbnail_id( $post_id ) );

		if ( empty( $featured_image ) ) {
			return $images;
		}

		// Add featured image URL to the list.
		$images[] = isset( $featured_image[0] ) ? esc_url( $featured_image[0] ) : '';

		return $images;
	}

	/**
	 * Parses content and retrieves images.
	 *
	 * @param int $post_id The ID of the post to retrieve images from post content for.
	 * @return array Images in the post content.
	 */
	protected function get_images_from_content( $post_id ) {
		// Holds our response.
		$images = array();

		// Gets the post object.
		$post = get_post( $post_id, OBJECT, 'raw' );

		// Bail early if no post content.
		if ( empty( $post->post_content ) ) {
			return $images;
		}

		// Render shortcodes etc.
		$post_content = apply_filters( 'the_content', $post->post_content );

		// Bail early if no content.
		if ( empty( $post_content ) ) {
			return $images;
		}

		// Create the domDocument and search for any images.
		$doc = new DOMDocument;

		// Disable errors for html5 tags.
		libxml_use_internal_errors( true );

		// Load the content and find all the images.
		$doc->loadHTML( $post_content );
		$tags = $doc->getElementsByTagName( 'img' );

		// Replace src in html.
		foreach ( $tags as $tag ) {
			// Get the value for the src attribute.
			$src = $tag->getAttribute( 'src' );

			// Skip if src is blank.
			if ( empty( $src ) ) {
				continue;
			}

			$images[] = $src;
		}

		return $images;
	}

	/**
	 * Get an attachment ID given a URL.
	 *
	 * @param string $url The URL to use to find the attachment.
	 * @return int Attachment ID on success, 0 on failure
	 */
	protected function get_attachment_id( $url ) {
		// Default value.
		$attachment_id = 0;

		// Get the site's upload directory.
		$dir = wp_upload_dir();

		// Bail early if this is not in the uploads directory.
		if ( false === strpos( $url, $dir['baseurl'] . '/' ) ) {
			return $attachment_id;
		}

		// Get the file's basename.
		$file = basename( $url );

		// Set the query arguments.
		$query_args = array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'fields'      => 'ids',
			'meta_query'  => array( // @codingStandardsIgnoreLine
				array(
					'value'   => $file,
					'compare' => 'LIKE',
					'key'     => '_wp_attachment_metadata',
				),
			)
		);

		// Run the query.
		$query = new WP_Query( $query_args );

		// Bail early if no posts.
		if ( ! $query->have_posts() ) {
			return $attachment_id;
		}

		// Loop through to find the correct post.
		foreach ( $query->posts as $post_id ) {
			// Get attachment meta data.
			$meta = wp_get_attachment_metadata( $post_id );

			// Get the original file.
			$original_file = basename( $meta['file'] );

			// Get cropped image sizes.
			$cropped_image_files = wp_list_pluck( $meta['sizes'], 'file' );

			// Skip if not a match.
			if ( ! ( $original_file === $file ) && ! in_array( $file, $cropped_image_files, true ) ) {
				continue;
			}

			// Set the attachment ID.
			$attachment_id = $post_id;

			// We only need one.
			break;
		}

		return $attachment_id;
	}

	/**
	 * Add missing dates to the RSS feed.
	 *
	 * @return  void
	 */
	public function add_dates_to_feed() {
		$date_format = 'c';

		// Get the published date.
		$published_date = get_the_date( $date_format, get_the_ID() );

		// Get the modified date.
		$modified_date = get_the_modified_date( $date_format, get_the_ID() );
		?>
		<mi:dateTimeWritten><?php echo esc_attr( $published_date ); ?></mi:dateTimeWritten>
		<dc:modified><?php echo esc_attr( $modified_date ); ?></dc:modified>
		<?php
	}
}

// Initilize this class.
add_action( 'init', array( 'WDS_Acme_RSS_Feed_Syndication_Updates', 'get_instance' ) );
