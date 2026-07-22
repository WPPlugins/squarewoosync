jQuery( document ).ready( function ( $ ) {
	const nonce = swsAjax.nonce;
	const ajaxUrl = ajaxurl;

	/* =============== EXPORT VALIDATION =============== */
	const exportBtn = $( '#export_to_square_button' );
	if ( exportBtn.length ) {
		const productId = exportBtn.data( 'product-id' );
		const exportErr = $( '<div>', {
			id: 'export-validation-errors',
			css: { color: 'red', 'margin-top': '10px' },
		} );
		exportBtn.after( exportErr );

		function validateExport() {
			const exportFields = $( '.sws-export-field:checked' )
				.map( ( _, el ) => $( el ).val() )
				.get();

			exportBtn.prop( 'disabled', true ).text( 'Checking…' );
			$.post(
				ajaxUrl,
				{
					action: 'check_export_validation',
					nonce,
					product_id: productId,
					export_fields: exportFields,
				},
				( res ) => {
					console.log( res );
					const isSuccess = res.success === true;
					exportBtn
						.prop( 'disabled', ! isSuccess )
						.text(
							isSuccess ? 'Export to Square' : 'Not Exportable'
						);

					if ( ! isSuccess && res.data?.reasons?.length ) {
						exportErr.html(
							`<p><strong>Export blocked due to the following issues:</strong></p><ul>${ res.data.reasons
								.map( ( r ) => `<li>${ r }</li>` )
								.join( '' ) }</ul>`
						);
					} else if ( isSuccess && res.data?.reasons?.length ) {
						exportErr.html(
							`<p><strong>Note:</strong> Some images will be skipped during export:</p><ul>${ res.data.reasons
								.map( ( r ) => `<li>${ r }</li>` )
								.join( '' ) }</ul>`
						);
					} else {
						exportErr.empty();
					}
				},
				'json'
			).fail( () => {
				exportBtn.prop( 'disabled', true ).text( 'Validation Error' );
				exportErr.html(
					'<p><strong>Error:</strong> Failed to validate export conditions.</p>'
				);
			} );
		}

		validateExport();
		$( document ).on( 'change', '.sws-export-field', validateExport );
	}

	/* =============== SYNC VALIDATION =============== */
	const syncBtn = $( '#sync_to_square_button' );
	if ( syncBtn.length ) {
		const productId = syncBtn.data( 'product-id' );
		const syncWarn = $( '<div>', {
			id: 'sync-validation-errors',
			css: { color: 'red', 'margin-top': '10px' },
		} );
		syncBtn.after( syncWarn );

		function validateSync() {
			const syncFields = $( '.sws-data-field:checked' )
				.map( ( _, el ) => $( el ).val() )
				.get();
			syncBtn.prop( 'disabled', true ).text( 'Checking…' );

			$.post(
				ajaxUrl,
				{
					action: 'check_sync_validation',
					nonce,
					product_id: productId,
					sync_fields: syncFields,
				},
				( res ) => {
					syncBtn.prop( 'disabled', false ).text( 'Sync to Square' );

					if (
						res.success &&
						( ! res.data?.reasons || res.data.reasons.length === 0 )
					) {
						syncWarn.empty();
					} else {
						const reasons = res.data?.reasons || [];
						const html = `<p><strong>The following data will be skipped during sync:</strong></p><ul>${ reasons
							.map( ( r ) => `<li>${ r }</li>` )
							.join( '' ) }</ul>`;
						syncWarn.html( html );
					}
				},
				'json'
			).fail( () => {
				syncBtn.prop( 'disabled', false ).text( 'Sync to Square' );
				$( '#post' ).prepend(
					'<div class="notice notice-error is-dismissible"><p>Sync validation failed unexpectedly.</p></div>'
				);
			} );
		}

		validateSync();
		$( document ).on( 'change', '.sws-data-field', validateSync );
	}

	/* =============== EXPORT CLICK → OPEN DIALOG =============== */
	$( document ).on( 'click', '#export_to_square_button', function ( e ) {
		e.preventDefault();
		if ( $( this ).prop( 'disabled' ) ) {
			return;
		}
		const productId = $( this ).data( 'product-id' );
		openExportModal( productId );
	} );

	function openExportModal( productId ) {
		const modal = $( '#sws-export-modal' );
		if ( ! modal.length ) {
			return;
		}
		modal
			.find( '#sws-find-matches-btn, #sws-confirm-export-btn' )
			.data( 'product-id', productId );
		// Reset state each open
		modal.find( '#sws-match-results' ).hide();
		modal.find( '.sws-match-list' ).empty();
		modal.find( '.sws-match-summary' ).text( '' );
		modal
			.find( '#sws-link-match-btn' )
			.prop( 'disabled', true )
			.text( 'Link Selected Match' );
		modal.find( '#sws-modal-feedback' ).empty();
		modal
			.find( '#sws-find-matches-btn' )
			.prop( 'disabled', false )
			.text( 'Find Square Matches' );
		modal
			.find( '#sws-confirm-export-btn' )
			.prop( 'disabled', false )
			.text( 'Create New in Square' );
		modal.css( 'display', 'flex' ).attr( 'aria-hidden', 'false' );
	}

	function closeExportModal() {
		$( '#sws-export-modal' ).hide().attr( 'aria-hidden', 'true' );
	}

	$( document ).on( 'click', '[data-sws-close]', function ( e ) {
		// Only close on backdrop / explicit close elements, not inside the panel
		if ( $( e.target ).is( '[data-sws-close]' ) ) {
			closeExportModal();
		}
	} );

	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' && $( '#sws-export-modal' ).is( ':visible' ) ) {
			closeExportModal();
		}
	} );

	/* =============== CONFIRM EXPORT (CREATE NEW IN SQUARE) =============== */
	$( document ).on( 'click', '#sws-confirm-export-btn', function ( e ) {
		e.preventDefault();
		const btn = $( this );
		const productId = btn.data( 'product-id' );
		const exportFields = $( '.sws-export-field:checked' )
			.map( ( _, el ) => $( el ).val() )
			.get();

		btn.prop( 'disabled', true ).text( 'Exporting…' );
		$( '#sws-find-matches-btn' ).prop( 'disabled', true );
		const feedback = $( '#sws-modal-feedback' ).empty();

		$.post(
			ajaxUrl,
			{
				action: 'export_to_square',
				nonce,
				product_id: productId,
				export_fields: exportFields,
			},
			( res ) => {
				if ( res.success ) {
					feedback.html(
						'<p class="success">' +
							( res.data?.message || 'Exported.' ) +
							'</p>'
					);
					setTimeout( () => location.reload(), 800 );
				} else {
					btn.prop( 'disabled', false ).text(
						'Create New in Square'
					);
					$( '#sws-find-matches-btn' ).prop( 'disabled', false );
					feedback.html(
						'<p class="error">' +
							( res.data?.message || 'Export failed.' ) +
							'</p>'
					);
				}
			},
			'json'
		).fail( () => {
			btn.prop( 'disabled', false ).text( 'Create New in Square' );
			$( '#sws-find-matches-btn' ).prop( 'disabled', false );
			$( '#sws-modal-feedback' ).html(
				'<p class="error">Error occurred while exporting.</p>'
			);
		} );
	} );

	/* =============== FIND SQUARE MATCHES =============== */
	$( document ).on( 'click', '#sws-find-matches-btn', function ( e ) {
		e.preventDefault();
		const btn = $( this );
		const productId = btn.data( 'product-id' );
		btn.prop( 'disabled', true ).text( 'Searching…' );
		$( '#sws-modal-feedback' ).empty();

		$.post(
			ajaxUrl,
			{
				action: 'sws_search_square_matches',
				nonce,
				product_id: productId,
			},
			( res ) => {
				btn.prop( 'disabled', false ).text( 'Find Square Matches' );
				if ( ! res.success ) {
					$( '#sws-modal-feedback' ).html(
						'<p class="error">' +
							( res.data?.message || 'Search failed.' ) +
							'</p>'
					);
					return;
				}
				renderMatchResults( res.data );
			},
			'json'
		).fail( () => {
			btn.prop( 'disabled', false ).text( 'Find Square Matches' );
			$( '#sws-modal-feedback' ).html(
				'<p class="error">Error occurred while searching Square.</p>'
			);
		} );
	} );

	function renderMatchResults( data ) {
		const container = $( '#sws-match-results' );
		const list = container.find( '.sws-match-list' ).empty();
		const summary = container.find( '.sws-match-summary' );
		const linkBtn = $( '#sws-link-match-btn' )
			.prop( 'disabled', true )
			.text( 'Link Selected Match' );
		const results = data?.results || [];
		const q = data?.query || {};
		const queryParts = [];
		if ( q.title ) {
			queryParts.push( 'title "' + q.title + '"' );
		}
		if ( q.skus && q.skus.length ) {
			queryParts.push(
				'sku' +
					( q.skus.length > 1 ? 's' : '' ) +
					' ' +
					q.skus.map( ( s ) => '"' + s + '"' ).join( ', ' )
			);
		}
		summary.text(
			results.length
				? 'Found ' +
						results.length +
						' Square product' +
						( results.length === 1 ? '' : 's' ) +
						' matching ' +
						queryParts.join( ' or ' ) +
						'. Select one to link.'
				: 'No matches found for ' +
						queryParts.join( ' or ' ) +
						'. You can still create a new product in Square.'
		);

		results.forEach( ( r ) => {
			const li = $( '<li>' );
			if ( r.already_linked ) {
				li.addClass( 'disabled' );
			}

			const reasons = ( r.matched_by || [] )
				.map(
					( reason ) =>
						'<span class="sws-match-tag">matched by ' +
						$( '<span>' ).text( reason ).html() +
						'</span>'
				)
				.join( '' );
			const linkedTag = r.already_linked
				? '<span class="sws-match-tag sws-match-tag-warn">already linked to a Woo product</span>'
				: '';
			const archivedTag = r.is_archived
				? '<span class="sws-match-tag sws-match-tag-warn">archived</span>'
				: '';

			let varHtml = '';
			if ( r.variations && r.variations.length ) {
				varHtml = '<ul class="sws-match-vars">';
				r.variations.forEach( ( v ) => {
					const sku = v.sku
						? ' · SKU ' + $( '<span>' ).text( v.sku ).html()
						: '';
					const price = v.price
						? ' · $' + $( '<span>' ).text( v.price ).html()
						: '';
					varHtml +=
						'<li>' +
						$( '<span>' )
							.text( v.name || '(unnamed)' )
							.html() +
						sku +
						price +
						'</li>';
				} );
				varHtml += '</ul>';
			}

			const radio = r.already_linked
				? ''
				: '<input type="radio" name="sws_match" value="' +
				  $( '<span>' ).text( r.id ).html() +
				  '">';

			li.html(
				'<label>' +
					radio +
					'<span style="flex:1">' +
					'<span class="sws-match-name">' +
					$( '<span>' ).text( r.name ).html() +
					'</span> ' +
					reasons +
					' ' +
					linkedTag +
					' ' +
					archivedTag +
					'<div class="sws-match-meta">' +
					r.variation_count +
					' variation' +
					( r.variation_count === 1 ? '' : 's' ) +
					( r.description
						? ' · ' +
						  $( '<span>' )
								.text(
									r.description.length > 120
										? r.description.slice( 0, 117 ) + '…'
										: r.description
								)
								.html()
						: '' ) +
					'</div>' +
					varHtml +
					'</span>' +
					'</label>'
			);
			list.append( li );
		} );

		container.show();
	}

	$( document ).on( 'change', 'input[name="sws_match"]', function () {
		$( '.sws-match-list li' ).removeClass( 'selected' );
		$( this ).closest( 'li' ).addClass( 'selected' );
		$( '#sws-link-match-btn' ).prop( 'disabled', false );
	} );

	$( document ).on( 'click', '.sws-match-list li', function ( e ) {
		if ( $( e.target ).is( 'input[type=radio]' ) ) {
			return;
		}
		const radio = $( this ).find( 'input[type=radio]' );
		if ( radio.length && ! radio.prop( 'checked' ) ) {
			radio.prop( 'checked', true ).trigger( 'change' );
		}
	} );

	/* =============== LINK SELECTED MATCH =============== */
	$( document ).on( 'click', '#sws-link-match-btn', function ( e ) {
		e.preventDefault();
		const selected = $( 'input[name="sws_match"]:checked' ).val();
		if ( ! selected ) {
			return;
		}
		const btn = $( this );
		const productId = $( '#sws-confirm-export-btn' ).data( 'product-id' );
		btn.prop( 'disabled', true ).text( 'Linking…' );
		$( '#sws-modal-feedback' ).empty();

		$.post(
			ajaxUrl,
			{
				action: 'sws_link_square_match',
				nonce,
				product_id: productId,
				square_item_id: selected,
			},
			( res ) => {
				if ( res.success ) {
					$( '#sws-modal-feedback' ).html(
						'<p class="success">' +
							( res.data?.message || 'Linked!' ) +
							'</p>'
					);
					setTimeout( () => location.reload(), 800 );
				} else {
					btn.prop( 'disabled', false ).text( 'Link Selected Match' );
					$( '#sws-modal-feedback' ).html(
						'<p class="error">' +
							( res.data?.message || 'Link failed.' ) +
							'</p>'
					);
				}
			},
			'json'
		).fail( () => {
			btn.prop( 'disabled', false ).text( 'Link Selected Match' );
			$( '#sws-modal-feedback' ).html(
				'<p class="error">Error occurred while linking.</p>'
			);
		} );
	} );

	/* =============== VIEW SQUARE PRODUCT =============== */
	$( document ).on( 'click', '#sws_view_square_product', function ( e ) {
		e.preventDefault();
		const btn = $( this );
		const productId = btn.data( 'product-id' );
		const detailsDiv = $( '#sws-square-product-details' );

		btn.prop( 'disabled', true ).text( 'Fetching…' );
		detailsDiv.html( '' );

		$.post(
			ajaxUrl,
			{
				action: 'sws_view_square_product',
				nonce,
				product_id: productId,
			},
			( res ) => {
				btn.prop( 'disabled', false ).text( 'View Square Product' );

				if ( res.success && res.data ) {
					const d = res.data;
					let html =
						'<table><tbody>' +
						'<tr><th>Name</th><td>' +
						$( '<span>' ).text( d.name ).html() +
						'</td></tr>' +
						'<tr><th>Type</th><td>' +
						$( '<span>' ).text( d.type ).html() +
						'</td></tr>' +
						'<tr><th>Status</th><td>' +
						( d.is_present ? 'Active' : 'Deleted' ) +
						'</td></tr>' +
						'<tr><th>Variations</th><td>' +
						d.variation_count +
						'</td></tr>';

					if ( d.updated_at ) {
						html +=
							'<tr><th>Last Updated</th><td>' +
							$( '<span>' )
								.text(
									new Date( d.updated_at ).toLocaleString()
								)
								.html() +
							'</td></tr>';
					}

					html += '</tbody></table>';

					if ( d.variations && d.variations.length ) {
						const locationLabel = d.location_name
							? $( '<span>' ).text( d.location_name ).html()
							: 'Stock';
						html +=
							'<table style="margin-top:8px"><thead><tr><th>Variation</th><th>SKU</th><th>Price</th><th>' +
							locationLabel +
							'</th></tr></thead><tbody>';
						d.variations.forEach( ( v ) => {
							let stockDisplay;
							if ( v.stock !== null && v.stock !== undefined ) {
								const qty = parseFloat( v.stock );
								const isLow = qty <= 5 && qty > 0;
								const isZero = qty <= 0;
								const color = isZero
									? '#d63638'
									: isLow
									? '#dba617'
									: '#00a32a';
								stockDisplay =
									'<span style="color:' +
									color +
									';font-weight:600">' +
									$( '<span>' ).text( String( qty ) ).html() +
									'</span>';
							} else {
								stockDisplay =
									'<span style="color:#999">—</span>';
							}
							html +=
								'<tr><td>' +
								$( '<span>' ).text( v.name ).html() +
								'</td><td>' +
								$( '<span>' )
									.text( v.sku || '—' )
									.html() +
								'</td><td>' +
								$( '<span>' ).text( v.price ).html() +
								'</td><td>' +
								stockDisplay +
								'</td></tr>';
						} );
						html += '</tbody></table>';
					}

					detailsDiv.html( html );
				} else {
					detailsDiv.html(
						'<p style="color:red">' +
							( res.data?.message || 'Failed to load.' ) +
							'</p>'
					);
				}
			},
			'json'
		).fail( () => {
			btn.prop( 'disabled', false ).text( 'View Square Product' );
			detailsDiv.html(
				'<p style="color:red">An error occurred while fetching Square product details.</p>'
			);
		} );
	} );

	/* =============== REMOVE SQUARE LINK =============== */
	$( document ).on( 'click', '#sws_unlink_square_product', function ( e ) {
		e.preventDefault();
		if (
			! confirm(
				'Are you sure? This will remove the Square link from this product and all its variations.'
			)
		) {
			return;
		}

		const btn = $( this );
		const productId = btn.data( 'product-id' );

		btn.prop( 'disabled', true ).text( 'Removing…' );

		$.post(
			ajaxUrl,
			{
				action: 'sws_unlink_square_product',
				nonce,
				product_id: productId,
			},
			( res ) => {
				if ( res.success ) {
					location.reload();
				} else {
					btn.prop( 'disabled', false ).text( 'Remove Link' );
					$( '#post' ).prepend(
						'<div class="notice notice-error is-dismissible"><p>' +
							( res.data?.message ||
								'Failed to remove Square link.' ) +
							'</p></div>'
					);
				}
			},
			'json'
		).fail( () => {
			btn.prop( 'disabled', false ).text( 'Remove Link' );
			$( '#post' ).prepend(
				'<div class="notice notice-error is-dismissible"><p>An error occurred while removing the Square link.</p></div>'
			);
		} );
	} );

	/* =============== SYNC CLICK =============== */
	$( document ).on( 'click', '#sync_to_square_button', function ( e ) {
		e.preventDefault();
		const productId = $( this ).data( 'product-id' );
		const syncFields = $( '.sws-data-field:checked' )
			.map( ( _, el ) => $( el ).val() )
			.get();

		$( this ).prop( 'disabled', true ).text( 'Updating…' );
		$.post(
			ajaxUrl,
			{
				action: 'sync_to_square',
				nonce,
				product_id: productId,
				sync_fields: syncFields,
			},
			( res ) => {
				const cls = res.success ? 'notice-success' : 'notice-error';
				$( '#post' ).prepend(
					`<div class="notice ${ cls } is-dismissible"><p>${ res.data.message }</p></div>`
				);
				$( this )
					.text( res.success ? 'Successfully Updated' : 'Failed' )
					.prop( 'disabled', ! res.success )
					.toggleClass( 'success-button', res.success );
			},
			'json'
		).fail( () => {
			$( '#post' ).prepend(
				'<div class="notice notice-error is-dismissible"><p>Error occurred while syncing.</p></div>'
			);
			$( this ).prop( 'disabled', true ).text( 'Failed' );
		} );
	} );
} );
