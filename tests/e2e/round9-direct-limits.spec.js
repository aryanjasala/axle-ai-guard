const { test, expect, wp } = require( './utils' );
const { installFixtures, removeFixtures, reset, direct } = require( './seed' );

// Every request here goes to the fake provider on the test site itself.
const SCREEN = '/wp-admin/tools.php?page=axle-ai-guard';

const option = ( name ) => {
	try {
		return JSON.parse( wp( 'option', 'get', name, '--format=json' ) );
	} catch ( error ) {
		return null;
	}
};
const bodies = () => option( 'aag_fixture_bodies' ) || [];
const lastCall = () => JSON.parse( wp( 'axle-ai-guard', 'calls', '--limit=1', '--format=json' ) )[ 0 ];
const mode = ( value ) => wp( 'axle-ai-guard', 'settings', 'set', 'direct_monitoring', value );

test.describe( 'Limits on calls that skip the AI Client', () => {
	test.beforeAll( () => {
		installFixtures();
	} );

	test.beforeEach( () => {
		reset();
	} );

	test.afterAll( () => {
		reset();
		removeFixtures();
	} );

	test( 'watched calls pass a used-up budget until the limits are applied from the overview', async ( { page } ) => {
		mode( 'watch' );
		wp( 'axle-ai-guard', 'budget', 'set', 'plugin:caller-direct', '--monthly-tokens=200' );
		expect( ( await direct() ).ai ).toBe( 200 );
		expect( ( await direct( { max_tokens: 1000 } ) ).ai ).toBe( 200 );

		await page.goto( SCREEN );
		const card = page.locator( '.aag-direct' );
		await expect( card ).toContainText( '1 plugin calls AI directly. Watched, not limited.' );
		await expect( card ).toContainText( 'cURL or Guzzle' );

		await card.getByRole( 'link', { name: 'Apply my limits to them too' } ).click();
		await expect( card ).toContainText( 'your limits would have stopped 1 of 2 direct calls' );
		await expect( card ).toContainText( 'Data rules cannot be tested on direct calls' );
		expect( option( 'axle_ai_guard_settings' ).direct_monitoring ).toBe( 'watch' );

		await card.getByRole( 'button', { name: 'Apply my limits' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Your limits now apply to direct calls.' );

		const sent = bodies().length;
		expect( await direct() ).toMatchObject( { ai: 'axle_ai_guard_blocked', rule: 'budget' } );
		expect( bodies() ).toHaveLength( sent );
		expect( lastCall() ).toMatchObject( { status: 'blocked', path: 'direct', rule: 'budget' } );

		await page.locator( '.aag-direct' ).getByRole( 'button', { name: 'Only watch them again' } ).click();
		expect( ( await direct() ).ai ).toBe( 200 );
	} );

	test( 'a registered email is redacted, and blocked when the body cannot be rewritten', async () => {
		mode( 'enforce' );
		expect( ( await direct( { prompt: 'Write to admin@example.com' } ) ).ai ).toBe( 200 );
		expect( bodies() ).toHaveLength( 1 );
		expect( bodies()[ 0 ] ).toContain( '[redacted:user_email]' );
		expect( bodies()[ 0 ] ).not.toContain( 'admin@example.com' );
		expect( lastCall() ).toMatchObject( { status: 'ok', path: 'direct', tokens: 150 } );

		expect( await direct( { prompt: 'Write to admin@example.com', shape: 'form' } ) ).toMatchObject( { ai: 'axle_ai_guard_blocked', rule: 'data:user_email' } );
		expect( bodies() ).toHaveLength( 1 );
	} );

	test( 'WP-CLI shows what the limits would stop', async () => {
		mode( 'watch' );
		wp( 'axle-ai-guard', 'budget', 'set', 'global', '--monthly-tokens=200' );
		await direct();
		await direct();
		expect( wp( 'axle-ai-guard', 'replay', 'direct' ) ).toContain( 'would have stopped 1 of 2 direct calls' );
	} );
} );
