import { useEffect, useState } from '@wordpress/element';
import { toast } from 'react-toastify';
import apiFetch from '@wordpress/api-fetch';
import { Cog8ToothIcon } from '@heroicons/react/24/outline';
import { classNames } from '../../utils/classHelper';
import { Link } from 'react-router-dom';
import AccessToken from '../../components/features/settings/general/AccessToken';
import Webhook from '../../components/features/settings/general/Webhook';
import SquareWoo from '../../components/features/settings/general/SquareWoo';
import WooSquare from '../../components/features/settings/general/WooSquare';
import useMenuFix from '../../components/hooks/useMenuFix';
import Locations from '../../components/features/settings/general/Locations';

const secondaryNavigation = [
	{
		name: 'General',
		href: '/settings/general',
		icon: Cog8ToothIcon,
		current: true,
	},
];
export default function Settings() {
	useMenuFix();
	const [settingsLoading, setSettingsLoading] = useState(true);
	const [locations, setLocations] = useState([]);
	const [settings, setSettings] = useState({
		location: "",
		squareAuto: {
			isActive: false,
			stock: true,
			sku: true,
			title: true,
			description: true,
			images: true,
			price: true,
			category: true,
		},
		wooAuto: {
			isActive: false,
			stock: false,
			sku: true,
			title: false,
			description: false,
			images: false,
			category: false,
			price: false,
		},
	});

	useEffect(() => {
		const getSettings = async () => {
			apiFetch({ path: '/sws/v1/settings', method: 'GET' })
				.then((res) => {
					setSettings(res);
					setSettingsLoading(false);
				})
				.catch((err) => {
					setSettingsLoading(false);
					toast({
						render: 'Failed to update settings: ' + err.message,
						type: 'error',
						isLoading: false,
						autoClose: false,
						closeOnClick: true,
					});
				});
		};
		getSettings();
	}, []);

	useEffect(() => {
		const getLocations = async () => {
			apiFetch({ path: "/sws/v1/settings/get-locations", method: "GET" })
				.then((res) => {
					setLocations(res.locations.data.locations);
					setSettingsLoading(false);
				})
				.catch((err) => {
					setSettingsLoading(false);
					toast({
						render: "Failed to get locations: " + err.message,
						type: "error",
						isLoading: false,
						autoClose: false,
						closeOnClick: true,
					});
				});
		};
		getLocations();
	}, []);

	const getLocations = async () => {
		apiFetch({ path: "/sws/v1/settings/get-locations", method: "GET" })
			.then((res) => {
				setLocations(res.locations.data.locations);
				setSettingsLoading(false);
			})
			.catch((err) => {
				setSettingsLoading(false);
				toast({
					render: "Failed to get locations: " + err.message,
					type: "error",
					isLoading: false,
					autoClose: false,
					closeOnClick: true,
				});
			});
	};

	const updateSettings = async (key, val) => {
		const id = toast.loading(`Updating setting: ${key}`);
		try {
			const result = await apiFetch({
				path: '/sws/v1/settings', // Updated path
				method: 'POST',
				data: { [key]: val },
			});
			if (result) {
				toast.update(id, {
					render: 'settings updated successfully',
					type: 'success',
					isLoading: false,
					autoClose: 2000,
					hideProgressBar: false,
					closeOnClick: true,
				});
				setSettings({ ...settings, ...result });
			}
		} catch (err) {
			toast.update(id, {
				render: 'Failed to update settings: ' + err.message,
				type: 'error',
				isLoading: false,
				autoClose: false,
				closeOnClick: true,
			});
		}
	};

	return (
		<>
			<div className="lg:flex lg:gap-x-16 bg-white rounded-2xl shadow-lg p-6">
				<aside className="flex border-b border-gray-900/5 lg:block lg:w-64 lg:flex-none lg:border-0 ">
					<nav className="flex-none px-4 sm:px-6 lg:px-0">
						<ul
							role="list"
							className="flex gap-x-3 gap-y-1 whitespace-nowrap lg:flex-col"
						>
							{secondaryNavigation.map((item) => (
								<li key={item.name}>
									<Link
										to={item.href}
										className={classNames(
											item.current
												? 'bg-gray-50 text-sky-600'
												: 'text-gray-700 hover:text-sky-600 hover:bg-gray-50',
											'group flex gap-x-3 rounded-lg py-2 pl-2 pr-3 text-sm leading-6 font-semibold'
										)}
									>
										<item.icon
											className={classNames(
												item.current
													? 'text-sky-600'
													: 'text-gray-400 group-hover:text-sky-600',
												'h-6 w-6 shrink-0'
											)}
											aria-hidden="true"
										/>
										{item.name}
									</Link>
								</li>
							))}
						</ul>
					</nav>
					<div className="mt-4 p-6 rounded-md relative bg-gray-900 overflow-hidden">
						<svg
							viewBox="0 0 1024 1024"
							className="absolute bottom-[-140%] left-[50%]   -translate-x-1/2 [mask-image:radial-gradient(closest-side,white,transparent)] w-[150%]"
							aria-hidden="true"
						>
							<circle
								cx={512}
								cy={512}
								r={512}
								fill="url(#827591b1-ce8c-4110-b064-7cb85a0b1217)"
								fillOpacity="0.7"
							/>
							<defs>
								<radialGradient id="827591b1-ce8c-4110-b064-7cb85a0b1217">
									<stop stopColor="#7775D6" />
									<stop offset={1} stopColor="#E935C1" />
								</radialGradient>
							</defs>
						</svg>
						<h4 className="text-xl font-bold tracking-tight text-white relative z-10">
							Ready to boost your productivity?
							<br />
							Get started today.
						</h4>
						<div className="flex items-center gap-x-6 lg:mt-0 lg:flex-shrink-0 relative z-10">
							<a
								href="https://squarewoosync.com"
								target="_blank"
								className="rounded-md bg-white px-3.5 py-2.5 text-sm font-semibold text-black shadow-sm hover:bg-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white mt-4"
							>
								Go Pro
							</a>
						</div>
					</div>
				</aside>
				<main className="px-4 sm:px-6 lg:flex-auto lg:px-0">
					{settingsLoading ? (
						<div>Loading...</div>
					) : (
						<>
							<AccessToken
								updateSettings={updateSettings}
								setSettings={setSettings}
								settings={settings}
								setLocations={setLocations}
								getLocations={getLocations}
							/>
							<Locations
								updateSettings={updateSettings}
								locations={locations}
								settings={settings}
							/>
							<Webhook />
							<SquareWoo
								settings={settings}
								updateSettings={updateSettings}
								settingsLoading={settingsLoading}
							/>
							<WooSquare
								settings={settings}
								updateSettings={updateSettings}
								settingsLoading={settingsLoading}
							/>
						</>
					)}
				</main>
			</div>
		</>
	);
}
