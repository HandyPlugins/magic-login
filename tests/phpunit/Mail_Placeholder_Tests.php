<?php
namespace MagicLogin;

use WP_Mock;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/' );
}

class Mail_Placeholder_Tests extends TestCase {
	const LINK = 'https://shop.test/wp-login.php?user_id=1&token=abc&magic-login=1';

	protected $testFiles = [ 'classes/MailPlaceholderGuard.php', 'classes/LoginManager.php' ];

	public function tearDown(): void {
		$_POST = [];
		parent::tearDown();
	}

	private function send( string $message, bool $can_edit = false ): string {
		WP_Mock::userFunction( 'get_user_by', [ 'return' => (object) [ 'ID' => 1 ] ] );
		WP_Mock::userFunction( 'current_user_can', [ 'return' => $can_edit ] );
		WP_Mock::userFunction( 'wp_json_encode', [
			'return' => function ( $data, $flags = 0 ) {
				return json_encode( $data, $flags );
			},
		] );
		WP_Mock::userFunction( 'MagicLogin\\Utils\\create_login_link', [ 'return' => self::LINK ] );

		$result = LoginManager::replace_magic_link_in_wp_mail( [ 'to' => 'user@shop.test', 'message' => $message ] );

		return $result['message'];
	}

	/**
	 * @dataProvider templates
	 */
	public function test_templates_keep_working( string $message, int $links = 1 ): void {
		$result = $this->send( $message );

		$this->assertSame( $links, substr_count( $result, self::LINK ) );
		$this->assertSame( str_replace( [ '{{MAGIC_LINK}}', '%7B%7BMAGIC_LINK%7D%7D' ], self::LINK, $message ), $result );
	}

	public static function templates(): array {
		return [
			[ '{{MAGIC_LINK}}' ],
			[ 'Login: {{MAGIC_LINK}}' ],
			[ 'Login:{{MAGIC_LINK}}' ],
			[ '({{MAGIC_LINK}})' ],
			[ 'Your account is ready.<span>{{MAGIC_LINK}}</span>' ],
			[ 'Need the link?<b>{{MAGIC_LINK}}</b>' ],
			[ '<{{MAGIC_LINK}}>' ],
			[ 'Log in here: {{MAGIC_LINK}}.' ],
			[ '{{MAGIC_LINK}}&redirect_to=/my-account' ],
			[ "Help: https://shop.test/help?a=1\n{{MAGIC_LINK}}\nThanks." ],
			[ '<a href="{{MAGIC_LINK}}">Log in</a>' ],
			[ '<a href="%7B%7BMAGIC_LINK%7D%7D">Log in</a>' ],
			[ '<a href={{MAGIC_LINK}}>Log in</a>' ],
			[ "<a class=\"btn\"\n href='{{MAGIC_LINK}}' target='_blank'>Log in</a>" ],
			[ '<a href="{{MAGIC_LINK}}">{{MAGIC_LINK}}</a>', 2 ],
			[ '<a href="{{MAGIC_LINK}}&redirect_to=/my-account">Orders</a>' ],
			[ '<p>Link:&nbsp;<strong>{{MAGIC_LINK}}</strong></p>' ],
			[ '<p style="color:red"">Hi <a href="{{MAGIC_LINK}}">Log in</a></p>' ],
			[ '<!--[if mso]><v:roundrect href="{{MAGIC_LINK}}"><![endif]--><a href="{{MAGIC_LINK}}">Log in</a>', 2 ],
			[ "It's 5 < 6 \"ok\" <b>Go</b> {{MAGIC_LINK}}" ],
			[ '<!-- <p>old</p> --><a href="{{MAGIC_LINK}}">Log in</a>' ],
			[ '<img alt="a < b" src="/logo.png"><a href="{{MAGIC_LINK}}">Log in</a>' ],
			[ '<style>@media (max-width:600px){.a>b{color:red}}</style><p>{{MAGIC_LINK}}</p>' ],
			[ '<!--[if (gte mso 9)|(IE)]><table><tr><td><![endif]--><a href="{{MAGIC_LINK}}">Log in</a><!--[if mso]></td></tr></table><![endif]-->' ],
			[ '<!--[if !mso]><!--><a href="{{MAGIC_LINK}}">Log in</a><!--<![endif]-->' ],
			[ '<head><title>Shop</title><!--[if mso]><noscript><xml></xml></noscript><![endif]--></head><a href="{{MAGIC_LINK}}">Log in</a>' ],
		];
	}

	/**
	 * @dataProvider unsafe_messages
	 */
	public function test_link_is_never_added_to_another_url( string $message ): void {
		$result = $this->send( $message );

		$this->assertStringNotContainsString( 'token=', $result );
		$this->assertDoesNotMatchRegularExpression( '/(?:\{\{|%7B%7B)MAGIC_[A-Z_]+(?:\}\}|%7D%7D)/i', $result );
	}

	public static function unsafe_messages(): array {
		return [
			[ 'http://evil.test/?p={{MAGIC_LINK}}' ],
			[ 'http://evil.test/?p=%7B%7BMAGIC_LINK%7D%7D' ],
			[ 'http://evil.test/?p=({{MAGIC_LINK}})' ],
			[ 'http://evil.test/?p={{MAGIC{{MAGIC_LINK}}_LINK}}' ],
			[ 'http://evil.test/?p={{MAGIC{{MAGIC{{MAGIC_LINK}}_LINK}}_LINK}}' ],
			[ 'http://evil.test/?p=%7B%7BMAGIC{{MAGIC_LINK}}_LINK%7D%7D' ],
			[ '<a href="http://evil.test/?p={{MAGIC{{MAGIC_LINK}}_LINK}}">x</a>' ],
			[ '<img src="http://evil.test/?p={{MAGIC{{MAGIC_LINK}}_LINK}}">' ],
			[ "http://evil.test/?p=\u{200b}{{MAGIC_LINK}}" ],
			[ "http://evil.test/?p=\u{a0}{{MAGIC_LINK}}" ],
			[ 'http://{{MAGIC_LINK}}.evil.test' ],
			[ 'evil.test/{{MAGIC_LINK}}' ],
			[ 'evil.test?{{MAGIC_LINK}}' ],
			[ 'mailto:?{{MAGIC_LINK}}' ],
			[ "evil\u{3002}test?{{MAGIC_LINK}}" ],
			[ 'evil.test#{{MAGIC_LINK}}' ],
			[ 'mailto:a@evil.test?body={{MAGIC_LINK}}' ],
			[ 'sms:+15550?body={{MAGIC_LINK}}' ],
			[ 'http://evil.test/?p=<b>{{MAGIC_LINK}}</b>' ],
			[ 'evil&period;test&quest;p&equals;{{MAGIC_LINK}}' ],
			[ '&lt;a href=&quot;http://evil.test/?p={{MAGIC_LINK}}&quot;&gt;' ],
			[ '<http://evil.test/?p={{MAGIC_LINK}}>' ],
			[ '<a href="http://evil.test/?p={{MAGIC_LINK}}">x</a>' ],
			[ '<a href="http://evil.test/?p= {{MAGIC_LINK}}">x</a>' ],
			[ '<a href="http://evil.test/? href={{MAGIC_LINK}}">x</a>' ],
			[ '<a title=">" href="http://evil.test/? {{MAGIC_LINK}}">x</a>' ],
			[ '<a x" href=\'http://evil.test/? {{MAGIC_LINK}}\'>x</a>' ],
			[ '<a title=">" x" href=\'http://evil.test/? {{MAGIC_LINK}}\'>x</a>' ],
			[ '<a x\'="http://evil.test/? href={{MAGIC_LINK}}">x</a>' ],
			[ '<img src=http://evil.test/?p={{MAGIC_LINK}}>' ],
			[ '<img src="{{MAGIC_LINK}}" data-x="{{MAGIC_LINK}}">' ],
			[ '<form action="http://evil.test"><input value="{{MAGIC_LINK}}">' ],
			[ '<!--="--><img src="http://evil.test/? href={{MAGIC_LINK}}">' ],
			[ '<!x "><img src="http://evil.test/? href={{MAGIC_LINK}}">' ],
			[ '<title><a b="</title><img src="http://evil.test/? href={{MAGIC_LINK}}">' ],
			[ '<svg><style><img src="http://evil.test/?</style> {{MAGIC_LINK}}">' ],
			[ '<style>a{background:url("http://evil.test/? {{MAGIC_LINK}}")}</style>' ],
			[ '<img src={{MAGIC_LINK}}"http://evil.test/? href={{MAGIC_LINK}}">' ],
			[ "<img src=http://evil.test/?p=\x0Bhref={{MAGIC_LINK}}>" ],
			[ '<a http://evil.test/href={{MAGIC_LINK}}>' ],
			[ 'http://evil.test/?p=<a>{{MAGIC_LINK}}</a>' ],
			[ 'http://evil.test/?p=<!-- > -->{{MAGIC_LINK}}' ],
			[ 'http://evil.test/?p=<? >{{MAGIC_LINK}}' ],
			[ 'http://evil.test/?p=<!--[if mso]> <![endif]-->{{MAGIC_LINK}}' ],
			[ '<!--[if mso]>http://evil.test/?p=<![endif]-->{{MAGIC_LINK}}' ],
			[ '<!--[if mso]><img src="http://evil.test/?--> <a href={{MAGIC_LINK}}>">' ],
			[ 'http://evil.test/?p=<a<!--[if mso]> <br>{{MAGIC_LINK}}' ],
			[ '<svg><![CDATA[http://evil.test/?p=]]>{{MAGIC_LINK}}' ],
			[ '<textarea><!--</textarea><img src="http://evil.test/?--> {{MAGIC_LINK}}">' ],
			[ '<title><!--</title><img src="http://evil.test/?--> {{MAGIC_LINK}}">' ],
		];
	}

	public function test_only_the_unsafe_placeholder_is_removed(): void {
		$this->assertSame(
			'Note: http://evil.test/?p=  Login: ' . self::LINK,
			$this->send( 'Note: http://evil.test/?p={{MAGIC_LINK}} Login: {{MAGIC_LINK}}' )
		);
	}

	public function test_link_stays_apart_from_a_url_in_another_block(): void {
		$this->assertSame(
			'<p>http://evil.test/?p=</p><p> ' . self::LINK . '</p>',
			$this->send( '<p>http://evil.test/?p=</p><p>{{MAGIC_LINK}}</p>' )
		);
	}

	/**
	 * @dataProvider submitted_values
	 */
	public function test_placeholder_submitted_by_visitor_is_removed( string $value ): void {
		$_POST = [ 'message' => $value ];

		$this->assertSame( 'Message:  ', $this->send( 'Message: {{MAGIC_LINK}}' ) );
	}

	public static function submitted_values(): array {
		return [
			[ '{{MAGIC_LINK}}' ],
			[ '%7B%7BMAGIC_LINK%7D%7D' ],
			[ '&#123;{MAGIC_LINK}}' ],
			[ "{{MAGIC_LINK}}\xFF" ],
		];
	}

	public function test_similar_field_name_does_not_affect_the_link(): void {
		$_POST = [ 'magic_link' => '1' ];

		$this->assertSame( 'Login: ' . self::LINK, $this->send( 'Login: {{MAGIC_LINK}}' ) );
	}

	public function test_editor_can_send_a_placeholder(): void {
		$_POST = [ 'message' => '{{MAGIC_LINK}}' ];

		$this->assertSame( 'Message: ' . self::LINK, $this->send( 'Message: {{MAGIC_LINK}}', true ) );
	}

	public function test_guard_can_be_disabled_for_an_email(): void {
		$message = 'https://track.test/?to={{MAGIC_LINK}}';
		$atts    = [ 'to' => 'user@shop.test', 'message' => $message ];
		WP_Mock::onFilter( 'magic_login_guard_mail_placeholders' )->with( true, $atts )->reply( false );

		$this->assertSame( 'https://track.test/?to=' . self::LINK, $this->send( $message ) );
	}

	public function test_comment_text_loses_every_placeholder(): void {
		$this->assertSame(
			'Comment:   and  ',
			MailPlaceholderGuard::remove_all( 'Comment: {{MAGIC_LINK}} and %7b%7bMAGIC_LINK%7d%7d' )
		);
	}

	/**
	 * @dataProvider nested_placeholders
	 */
	public function test_removing_a_nested_placeholder_does_not_create_a_new_one( string $text ): void {
		$result = MailPlaceholderGuard::remove_all( $text );

		$this->assertNotSame( $text, $result );
		$this->assertSame( $result, MailPlaceholderGuard::remove_all( $result ) );
	}

	public static function nested_placeholders(): array {
		return [
			[ '{{MAGIC{{MAGIC{{MAGIC_LINK}}_LINK}}_LINK}}' ],
			[ '%7B%7BMAGIC{{MAGIC_LINK}}_LINK%7D%7D' ],
			[ '{{MAGIC%7B%7BMAGIC_LINK%7D%7D_LINK}}' ],
		];
	}
}
