/**
 * Criz Forms block: pick a form, see a live server-rendered preview. No build step.
 */
(function (wp) {
	'use strict';
	if (!wp || !wp.blocks) {
		return;
	}
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var Placeholder = wp.components.Placeholder;
	var ServerSideRender = wp.serverSideRender;
	var forms = window.CrizFormsBlockForms || [];
	var options = [{ value: 0, label: __('Choose a form…', 'criz-forms') }].concat(forms);
	var name = window.CrizFormsBlockName || 'Criz Forms';

	wp.blocks.registerBlockType('criz-forms/form', {
		apiVersion: 3,
		title: name,
		icon: 'feedback',
		category: 'widgets',
		attributes: { formId: { type: 'number', default: 0 } },
		edit: function (props) {
			var blockProps = useBlockProps();
			var picker = el(SelectControl, {
				label: __('Form', 'criz-forms'),
				value: props.attributes.formId,
				options: options,
				onChange: function (v) {
					props.setAttributes({ formId: parseInt(v, 10) || 0 });
				}
			});
			return el(
				'div',
				blockProps,
				el(
					InspectorControls,
					null,
					el(PanelBody, { title: __('Form', 'criz-forms') }, picker)
				),
				props.attributes.formId
					? el(ServerSideRender, {
							block: 'criz-forms/form',
							attributes: props.attributes
						})
					: el(
							Placeholder,
							{
								icon: 'feedback',
								label: name,
								instructions: forms.length
									? __('Pick which form to show.', 'criz-forms')
									: name +
										' → ' +
										__('Forms: create a form there first.', 'criz-forms')
							},
							picker
						)
			);
		},
		save: function () {
			return null;
		}
	});
})(window.wp);
