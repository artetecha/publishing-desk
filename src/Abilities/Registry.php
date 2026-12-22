<?php
/**
 * Registers the Publishing Desk abilities with the WordPress Abilities API.
 *
 * Abilities are the portable layer: the MCP server exposes them to AI
 * clients, and the Abilities REST API (wp-abilities/v1) exposes the
 * JSON-safe ones to plain HTTP automation such as n8n.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\Abilities;

defined( 'ABSPATH' ) || exit;

final class Registry {

	public const CATEGORY = 'publishing-desk';

	/** Ability names in the order the MCP server lists them. */
	public const ABILITIES = array(
		'publishing-desk/get-site-profile',
		'publishing-desk/list-articles',
		'publishing-desk/get-article',
		'publishing-desk/save-article',
		'publishing-desk/generate-image',
		'publishing-desk/import-image',
		'publishing-desk/list-media',
		'publishing-desk/update-image',
		'publishing-desk/preview-image',
		'publishing-desk/delete-image',
	);

	public static function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Publishing Desk', 'publishing-desk' ),
				'description' => __( 'Hand finished articles and hero images from an AI assistant to WordPress.', 'publishing-desk' ),
			)
		);
	}

	public static function register(): void {
		$empty = array(
			'type'                 => 'object',
			'properties'           => new \stdClass(),
			'additionalProperties' => false,
		);

		$image_details = array(
			'alt_text'    => array(
				'type'        => 'string',
				'minLength'   => 1,
				'maxLength'   => 250,
				'description' => 'Alternative text for screen readers: what the image shows, in one sentence, in the language of the article. Do not start with "Image of".',
			),
			'title'       => array(
				'type'        => 'string',
				'description' => 'Media library title. Defaults to a title derived from the filename.',
			),
			'caption'     => array(
				'type'        => 'string',
				'description' => 'Visible caption, if the image should carry one. Leave empty for a hero image without a caption.',
			),
			'description' => array(
				'type'        => 'string',
				'description' => 'Longer media library description: subject, composition and why it suits the article.',
			),
			'filename'    => array(
				'type'        => 'string',
				'description' => 'Base filename in lowercase-hyphenated form, without extension, e.g. "abraham-under-the-stars".',
			),
		);

		self::ability(
			'get-site-profile',
			array(
				'label'               => __( 'Get site profile', 'publishing-desk' ),
				'description'         => 'Call this first. Returns the site language, the editorial guidelines the site owner wants followed, every category, tag and other post taxonomy with its existing terms, what statuses you may set, and whether image generation is available. Reuse existing terms wherever they fit.',
				'input_schema'        => $empty,
				'execute_callback'    => array( SiteProfile::class, 'execute' ),
				'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
				'annotations'         => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			)
		);

		self::ability(
			'list-articles',
			array(
				'label'               => __( 'List articles', 'publishing-desk' ),
				'description'         => 'Lists posts with their status, publication date, last-modified date and links. By default the most recently modified come first, which suits finding a draft to revise; set orderby to "date" for the most recently published or scheduled first.',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'status'   => array(
							'type'    => 'string',
							'enum'    => array( 'any', 'draft', 'pending', 'future', 'publish', 'private' ),
							'default' => 'any',
						),
						'search'   => array( 'type' => 'string', 'description' => 'Words to search for in title and content.' ),
						'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ),
						'orderby'  => array(
							'type'        => 'string',
							'enum'        => array( 'modified', 'date' ),
							'default'     => 'modified',
							'description' => '"modified": most recently changed first. "date": newest publication date first (a draft without a set date counts as dated when it was last saved).',
						),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( Articles::class, 'list' ),
				'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
				'annotations'         => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			)
		);

		self::ability(
			'get-article',
			array(
				'label'               => __( 'Get article', 'publishing-desk' ),
				'description'         => 'Returns one post: title, status, excerpt, block content, footnotes, terms, featured image and links.',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'post_id' => array( 'type' => 'integer', 'minimum' => 1 ) ),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( Articles::class, 'get' ),
				'permission_callback' => static fn( $input ) => current_user_can( 'edit_post', (int) ( $input['post_id'] ?? 0 ) ),
				'annotations'         => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			)
		);

		self::ability(
			'save-article',
			array(
				'label'               => __( 'Save article', 'publishing-desk' ),
				'description'         => 'Creates a post from Markdown, or updates one you created earlier when post_id is given. Converts Markdown to editor blocks, turns [^1] footnotes into native WordPress footnotes, assigns taxonomies, excerpt and featured image, and saves it as a draft unless another allowed status is requested. Nothing is written if any category is unknown. Returns preview and edit links for the human to review and publish.',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'              => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Update this existing post instead of creating one. Fields you omit are left as they are.',
						),
						'title'                => array(
							'type'        => 'string',
							'description' => 'Post title. If omitted on create, a leading "# Heading" in the Markdown becomes the title.',
						),
						'content_markdown'     => array(
							'type'        => 'string',
							'description' => 'The full article body in Markdown (CommonMark plus tables, strikethrough and [^n] footnotes). Quote attributions: end a blockquote with a paragraph starting "— ".',
						),
						'excerpt'              => array(
							'type'        => 'string',
							'maxLength'   => 400,
							'description' => 'One or two sentences, 140–160 characters ideally. Used in listings, social previews and as the search description.',
						),
						'slug'                 => array(
							'type'        => 'string',
							'description' => 'URL slug. Defaults to one derived from the title.',
						),
						'categories'           => array(
							'type'        => 'array',
							'items'       => array( 'type' => array( 'string', 'integer' ) ),
							'description' => 'Existing category names, slugs or IDs.',
						),
						'tags'                 => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Tag names. Prefer existing tags; missing ones are created and reported.',
						),
						'terms'                => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'  => 'array',
								'items' => array( 'type' => array( 'string', 'integer' ) ),
							),
							'description'          => 'Other taxonomies from the site profile, keyed by taxonomy name, e.g. {"series": ["Acts"]}.',
						),
						'allow_new_categories' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'Create missing categories (and other hierarchical terms) instead of refusing. Only when the user asked for a new one.',
						),
						'featured_image_id'    => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Attachment ID from generate-image or import-image.',
						),
						'status'               => array(
							'type'        => 'string',
							'enum'        => array( 'draft', 'pending', 'future', 'publish' ),
							'default'     => 'draft',
							'description' => 'draft (default) or pending for review. future and publish only if the site profile allows them.',
						),
						'publish_date'         => array(
							'type'        => 'string',
							'description' => 'For status future: local date and time, e.g. "2027-01-10 07:00".',
						),
						'translations'         => array(
							'type'        => 'array',
							'items'       => array(
								'type'                 => 'object',
								'properties'           => array(
									'locale' => array( 'type' => 'string', 'description' => 'BCP 47 tag, e.g. "it" or "en-GB".' ),
									'url'    => array( 'type' => 'string', 'format' => 'uri' ),
								),
								'required'             => array( 'locale', 'url' ),
								'additionalProperties' => false,
							),
							'description' => 'The same article in other languages, possibly on other sites. Output as hreflang links.',
						),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( Articles::class, 'save' ),
				'permission_callback' => static function ( $input ) {
					$post_id = (int) ( $input['post_id'] ?? 0 );
					return $post_id ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'edit_posts' );
				},
				'annotations'         => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
			)
		);

		self::ability(
			'generate-image',
			array(
				'label'               => __( 'Generate image', 'publishing-desk' ),
				'description'         => 'Generates an image from a prompt with the site\'s configured image model, stores it in the media library with its alt text, caption and description, and returns the attachment ID. Write a concrete visual prompt (subject, setting, light, style, no text in the image). Then call preview-image so you and the user can check it before using it as featured_image_id; call again with a revised prompt if it misses. To change its alt text, title, caption or description later, use update-image.',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'prompt'       => array( 'type' => 'string', 'minLength' => 10, 'maxLength' => 4000 ),
						'aspect_ratio' => array(
							'type'    => 'string',
							'enum'    => array( '16:9', '3:2', '4:3', '1:1', '21:9', '2:3', '3:4', '9:16' ),
							'default' => '16:9',
						),
						'model'        => array( 'type' => 'string', 'description' => 'Override the site default model, e.g. "openai/gpt-image-2".' ),
					) + $image_details,
					'required'             => array( 'prompt', 'alt_text' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( Images::class, 'generate' ),
				'permission_callback' => static fn() => current_user_can( 'upload_files' ),
				'annotations'         => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false, 'open_world' => true ),
			)
		);

		self::ability(
			'import-image',
			array(
				'label'               => __( 'Import image', 'publishing-desk' ),
				'description'         => 'Stores an existing image in the media library with its metadata: give either a public URL or base64 data (small images only). Use generate-image instead when the user wants a new image. To change the metadata later, use update-image.',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'url'         => array( 'type' => 'string', 'format' => 'uri' ),
						'data_base64' => array( 'type' => 'string', 'description' => 'Raw base64 image data, no data: prefix.' ),
					) + $image_details,
					'required'             => array( 'alt_text' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( Images::class, 'import' ),
				'permission_callback' => static fn() => current_user_can( 'upload_files' ),
				'annotations'         => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false, 'open_world' => true ),
			)
		);

		self::ability(
			'list-media',
			array(
				'label'               => __( 'List media', 'publishing-desk' ),
				'description'         => 'Lists images in the media library, newest first, with their attachment ID, alt text, title, caption, description, file URL and size. Use it to find an image\'s attachment_id for update-image, preview-image or featured_image_id. search matches the title, caption, description and file name; missing_alt lists only images without alt text. editable says whether you may change an image with update-image.',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'search'      => array( 'type' => 'string', 'description' => 'Words to search for in the title, caption, description and file name.' ),
						'missing_alt' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'Only images with no alt text.',
						),
						'per_page'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ),
						// The cap keeps the paging offset an integer; 10,000 pages of 50 is half a million images.
						'page'        => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 10000,
							'default'     => 1,
							'description' => 'At most 10,000, even if total_pages is higher: to reach images beyond that, raise per_page or narrow search.',
						),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( Images::class, 'list' ),
				// The same capability the wp-admin media library requires.
				'permission_callback' => static fn() => current_user_can( 'upload_files' ),
				'annotations'         => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			)
		);

		self::ability(
			'update-image',
			array(
				'label'               => __( 'Update image', 'publishing-desk' ),
				'description'         => 'Changes the alt text, title, caption or description of an image already in the media library, including images uploaded by hand in wp-admin. Give attachment_id (list-media finds it) and only the fields to change; fields you omit are left as they are. An empty caption removes it. The file itself is not touched. Returns the attachment\'s final values.',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'attachment_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'alt_text'      => $image_details['alt_text'],
						'title'         => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => 'Media library title.',
						),
						'caption'       => array(
							'type'        => 'string',
							'description' => 'Visible caption. An empty string removes the caption.',
						),
						'description'   => $image_details['description'],
					),
					'required'             => array( 'attachment_id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( Images::class, 'update' ),
				// update() also requires edit_post on the attachment, before it writes anything.
				'permission_callback' => static fn() => current_user_can( 'upload_files' ),
				'annotations'         => array( 'readonly' => false, 'destructive' => false, 'idempotent' => true ),
			)
		);

		self::ability(
			'preview-image',
			array(
				'label'               => __( 'Preview image', 'publishing-desk' ),
				'description'         => 'Returns a media library image as image content so you can see it and show it to the user.',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'attachment_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'size'          => array(
							'type'    => 'string',
							'enum'    => array( 'thumbnail', 'medium', 'medium_large', 'large' ),
							'default' => 'medium_large',
						),
					),
					'required'             => array( 'attachment_id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( Images::class, 'preview' ),
				'permission_callback' => static fn( $input ) => current_user_can( 'read_post', (int) ( $input['attachment_id'] ?? 0 ) ),
				'annotations'         => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
				// Binary image content only makes sense over MCP.
				'rest'                => false,
			)
		);

		self::ability(
			'delete-image',
			array(
				'label'               => __( 'Delete image', 'publishing-desk' ),
				'description'         => 'Deletes an image that this tool generated or imported, provided no post uses it as its featured image. Use it to discard rejected generations.',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'attachment_id' => array( 'type' => 'integer', 'minimum' => 1 ) ),
					'required'             => array( 'attachment_id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( Images::class, 'delete' ),
				'permission_callback' => static fn( $input ) => current_user_can( 'delete_post', (int) ( $input['attachment_id'] ?? 0 ) ),
				'annotations'         => array( 'readonly' => false, 'destructive' => true, 'idempotent' => true ),
			)
		);
	}

	private static function ability( string $name, array $args ): void {
		$rest        = $args['rest'] ?? true;
		$annotations = $args['annotations'];
		unset( $args['rest'], $args['annotations'] );

		$args['category'] = self::CATEGORY;
		$args['meta']     = array(
			'annotations'  => $annotations,
			'show_in_rest' => $rest,
			// Listed as direct tools on the plugin's own MCP server, and discoverable through the adapter's default server.
			'mcp'          => array( 'public' => true ),
		);

		wp_register_ability( 'publishing-desk/' . $name, $args );
	}
}
