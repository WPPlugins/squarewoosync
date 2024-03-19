import {
	BugAntIcon,
	ChatBubbleLeftRightIcon,
	ComputerDesktopIcon,
} from '@heroicons/react/24/outline';

const supportData = [
	{
		icon: (
			<ChatBubbleLeftRightIcon
				className="h-6 w-6 text-white"
				aria-hidden="true"
			/>
		),
		title: 'Sales/License support',
		description:
			'Wish to talk to us about your license or have another question related to sales?',
	},
	{
		icon: <BugAntIcon className="h-6 w-6 text-white" aria-hidden="true" />,
		title: 'Bug reports',
		description:
			'Found a bug? Let us know so we can jump on it right away! And thank you for your help!',
	},
	{
		icon: (
			<ComputerDesktopIcon
				className="h-6 w-6 text-white"
				aria-hidden="true"
			/>
		),
		title: 'Technical support',
		description:
			"Can't figure out how to set up this plugin or having another technical issue? Let us know and we would be glad to assist you.",
	},
];

const SupportItem = ( { icon, title, description } ) => (
	<div className="flex gap-x-4">
		<div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-sky-600">
			{ icon }
		</div>
		<div>
			<h3 className="text-sm font-semibold text-gray-900">{ title }</h3>
			<p className="text-gray-600">{ description }</p>
			<p>
				<a
					href="https://sync.pixeldev.com.au/#contact"
					target="_blank"
					className="text-sm font-semibold text-sky-600"
				>
					Contact us <span aria-hidden="true">&rarr;</span>
				</a>
			</p>
		</div>
	</div>
);

export default function Contact() {
	return (
		<div className="isolate bg-white p-5 rounded-xl">
			<div className="">
				<h3 className="text-base font-semibold leading-6 text-gray-900">
					Support
				</h3>
			</div>
			<div className="mt-3 space-y-4">
				{ supportData.map( ( support, index ) => (
					<SupportItem key={ index } { ...support } />
				) ) }
			</div>
		</div>
	);
}
