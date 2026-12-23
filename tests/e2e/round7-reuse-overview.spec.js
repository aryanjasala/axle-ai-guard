// The Overview shows how many answers were reused and what they saved, once there is one.
const { test, expect, wp } = require( './utils' );
const { installFixtures, removeFixtures, reset } = require( './seed' );

const SCREEN = '/wp-admin/tools.php?page=axle-ai-guard';

test.describe( 'Reuse on the Overview', () => {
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

	test( 'the reuse cards show only after an answer was reused', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( page.locator( '.aag-card' ).first() ).toBeVisible();
		await expect( page.locator( '[data-card="month-reused"]' ) ).toHaveCount( 0 );

		const month = wp( 'eval', 'echo AryanX\\Axle\\AiGuard\\Usage::periods()["month"];' ).trim();
		wp( 'db', 'query', `INSERT INTO wp_axle_ai_guard_usage (period, subject, calls, tokens, cost_micros, blocked) VALUES ('${ month }', 'reuse', 3, 900, 2700, 0)` );

		await page.goto( SCREEN );
		await expect( page.locator( '[data-card="month-reused"] .aag-card-value' ) ).toHaveText( '3' );
		await expect( page.locator( '[data-card="month-saved"]' ) ).toBeVisible();
		await expect( page.locator( '[data-card="month-saved"] .aag-card-label' ) ).toHaveText( 'Estimated cost saved this month' );
	} );
} );
