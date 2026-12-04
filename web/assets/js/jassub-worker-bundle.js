/* JASSUB 2.5.38, built by tools/build-jassub.mjs. */
// node_modules/abslink/src/types.js
const WireValueType = {
	RAW: "RAW",
	PROXY: "PROXY",
	THROW: "THROW",
	HANDLER: "HANDLER"
};
const MessageType = {
	GET: "GET",
	SET: "SET",
	APPLY: "APPLY",
	CONSTRUCT: "CONSTRUCT",
	RELEASE: "RELEASE"
};

// node_modules/abslink/src/abslink.js
const proxyMarker = Symbol("Abslink.proxy");
const releaseProxy = Symbol("Abslink.releaseProxy");
const finalizer = Symbol("Abslink.finalizer");
const throwMarker = Symbol("Abslink.thrown");
const isObject = (val) => typeof val === "object" && val !== null || typeof val === "function";
/**
* Internal transfer handle to handle objects marked to proxy.
*/
const proxyTransferHandler = {
	canHandle: (val) => isObject(val) && proxyMarker in val,
	serialize(obj, ep) {
		const markerID = obj[proxyMarker];
		expose$1(obj, ep, markerID);
		return [markerID, []];
	},
	deserialize(markerID, ep) {
		return wrap(ep, markerID);
	}
};
/**
* Internal transfer handler to handle thrown exceptions.
*/
const throwTransferHandler = {
	canHandle: (value) => isObject(value) && throwMarker in value,
	serialize({ value }) {
		let serialized;
		if (value instanceof Error) serialized = {
			isError: true,
			value: {
				message: value.message,
				name: value.name,
				stack: value.stack
			}
		};
		else serialized = {
			isError: false,
			value
		};
		return [serialized, []];
	},
	deserialize(serialized) {
		if (serialized.isError) throw Object.assign(new Error(serialized.value.message), serialized.value);
		throw serialized.value;
	}
};
/**
* Allows customizing the serialization of certain values.
*/
const transferHandlers = /* @__PURE__ */ new Map([["proxy", proxyTransferHandler], ["throw", throwTransferHandler]]);
function filterPath(path, obj) {
	let parent = obj;
	const parentPath = path.slice(0, -1);
	for (const segment of parentPath) if (Object.prototype.hasOwnProperty.call(parent, segment)) parent = parent[segment];
	const lastSegment = path[path.length - 1];
	const RawValue = lastSegment ? parent[lastSegment] : parent;
	return {
		parent,
		RawValue,
		lastSegment
	};
}
function expose$1(obj, ep, rootMarkerID) {
	ep.on("message", function callback(data) {
		if (!data) return;
		const { id, type, path, markerID } = {
			path: [],
			...data
		};
		if (markerID !== rootMarkerID) return;
		const argumentList = (data.argumentList ?? []).map((v) => fromWireValue(v, ep));
		let returnValue;
		try {
			const { parent, RawValue, lastSegment } = filterPath(path, obj);
			switch (type) {
				case MessageType.GET:
					returnValue = RawValue;
					break;
				case MessageType.SET:
					parent[lastSegment] = fromWireValue(data.value, ep);
					returnValue = true;
					break;
				case MessageType.APPLY:
					returnValue = RawValue.apply(parent, argumentList);
					break;
				case MessageType.CONSTRUCT:
					returnValue = new RawValue(...argumentList);
					break;
				case MessageType.RELEASE:
					returnValue = void 0;
					break;
				default: return;
			}
		} catch (value) {
			returnValue = {
				value,
				[throwMarker]: 0
			};
		}
		Promise.resolve(returnValue).catch((value) => {
			return {
				value,
				[throwMarker]: 0
			};
		}).then((returnValue) => {
			if (type === MessageType.CONSTRUCT && !(isObject(returnValue) && throwMarker in returnValue)) returnValue = proxy(returnValue);
			const [wireValue, transfer] = toWireValue(returnValue, ep);
			ep.postMessage({
				...wireValue,
				id,
				markerID: rootMarkerID
			}, transfer);
			if (type === MessageType.RELEASE) {
				ep.off("message", callback);
				obj[finalizer]?.();
			}
		}).catch((_) => {
			const [wireValue, transfer] = toWireValue({
				value: /* @__PURE__ */ new TypeError("Unserializable return value"),
				[throwMarker]: 0
			}, ep);
			ep.postMessage({
				...wireValue,
				id,
				markerID: rootMarkerID
			}, transfer);
		});
	});
	return obj;
}
function wrap(endpoint, rootMarkerID) {
	const pendingListeners = /* @__PURE__ */ new Map();
	endpoint.on("message", (data) => {
		if (!data?.id) return;
		const resolver = pendingListeners.get(data.id);
		if (!resolver) return;
		try {
			resolver(data);
		} finally {
			pendingListeners.delete(data.id);
		}
	});
	return createProxy({
		endpoint,
		pendingListeners,
		rootMarkerID
	});
}
function throwIfProxyReleased(isReleased) {
	if (isReleased) throw new Error("Proxy has been released and is not useable");
}
async function releaseEndpoint(epWithPendingListeners) {
	await requestResponseMessage(epWithPendingListeners, { type: MessageType.RELEASE });
}
const proxyCounter = /* @__PURE__ */ new WeakMap();
const proxyFinalizers = "FinalizationRegistry" in globalThis && new FinalizationRegistry((epWithPendingListeners) => {
	const newCount = (proxyCounter.get(epWithPendingListeners) ?? 0) - 1;
	proxyCounter.set(epWithPendingListeners, newCount);
	if (newCount === 0) releaseEndpoint(epWithPendingListeners).finally(() => {
		epWithPendingListeners.pendingListeners.clear();
	});
});
function registerProxy(proxy, epWithPendingListeners) {
	const newCount = (proxyCounter.get(epWithPendingListeners) ?? 0) + 1;
	proxyCounter.set(epWithPendingListeners, newCount);
	if (proxyFinalizers) proxyFinalizers.register(proxy, epWithPendingListeners, proxy);
}
function unregisterProxy(proxy) {
	if (proxyFinalizers) proxyFinalizers.unregister(proxy);
}
function createProxy(epWithPendingListeners, path = []) {
	let isProxyReleased = false;
	const propProxyCache = /* @__PURE__ */ new Map();
	const proxy = new Proxy(function() {}, {
		get(_target, prop) {
			throwIfProxyReleased(isProxyReleased);
			if (prop === releaseProxy) return async () => {
				for (const subProxy of propProxyCache.values()) subProxy[releaseProxy]();
				propProxyCache.clear();
				unregisterProxy(proxy);
				releaseEndpoint(epWithPendingListeners).finally(() => {
					epWithPendingListeners.pendingListeners.clear();
				});
				isProxyReleased = true;
			};
			if (prop === "then") {
				if (path.length === 0) return { then: () => proxy };
				const r = requestResponseMessage(epWithPendingListeners, {
					type: MessageType.GET,
					path: path.map((p) => p.toString())
				}).then((v) => fromWireValue(v, epWithPendingListeners.endpoint));
				return r.then.bind(r);
			}
			const cachedProxy = propProxyCache.get(prop);
			if (cachedProxy) return cachedProxy;
			const propProxy = createProxy(epWithPendingListeners, [...path, prop]);
			propProxyCache.set(prop, propProxy);
			return propProxy;
		},
		set(_target, prop, rawValue) {
			throwIfProxyReleased(isProxyReleased);
			const [value, transfer] = toWireValue(rawValue, epWithPendingListeners.endpoint);
			return requestResponseMessage(epWithPendingListeners, {
				type: MessageType.SET,
				path: [...path, prop].map((p) => p.toString()),
				value
			}, transfer).then((v) => fromWireValue(v, epWithPendingListeners.endpoint));
		},
		apply(_target, _thisArg, rawArgumentList) {
			throwIfProxyReleased(isProxyReleased);
			if (path[path.length - 1] === "bind") return createProxy(epWithPendingListeners, path.slice(0, -1));
			const [argumentList, transfer] = processArguments(rawArgumentList, epWithPendingListeners);
			return requestResponseMessage(epWithPendingListeners, {
				type: MessageType.APPLY,
				path: path.map((p) => p.toString()),
				argumentList
			}, transfer).then((v) => fromWireValue(v, epWithPendingListeners.endpoint));
		},
		construct(_target, rawArgumentList) {
			throwIfProxyReleased(isProxyReleased);
			const [argumentList, transfer] = processArguments(rawArgumentList, epWithPendingListeners);
			return requestResponseMessage(epWithPendingListeners, {
				type: MessageType.CONSTRUCT,
				path: path.map((p) => p.toString()),
				argumentList
			}, transfer).then((v) => fromWireValue(v, epWithPendingListeners.endpoint));
		}
	});
	registerProxy(proxy, epWithPendingListeners);
	return proxy;
}
const transferCache = /* @__PURE__ */ new WeakMap();
function processArguments(argumentList, epWithPendingListeners) {
	const wireValues = [];
	const transferables = [];
	for (const argument of argumentList) {
		const [wireValue, transfer] = toWireValue(argument, epWithPendingListeners.endpoint);
		wireValues.push(wireValue);
		transferables.push(...transfer);
	}
	return [wireValues, transferables];
}
function proxy(obj) {
	return Object.assign(obj, { [proxyMarker]: randomId() });
}
function toWireValue(value, ep) {
	for (const [name, handler] of transferHandlers) if (handler.canHandle(value)) {
		const [serializedValue, transfer] = handler.serialize(value, ep);
		return [{
			type: WireValueType.HANDLER,
			name,
			value: serializedValue
		}, transfer];
	}
	return [{
		type: WireValueType.RAW,
		value
	}, transferCache.get(value) ?? []];
}
function fromWireValue(value, ep) {
	switch (value.type) {
		case WireValueType.HANDLER: return transferHandlers.get(value.name).deserialize(value.value, ep);
		case WireValueType.RAW: return value.value;
	}
}
function requestResponseMessage(ep, msg, transfer = []) {
	return new Promise((resolve) => {
		const id = randomId();
		ep.pendingListeners.set(id, resolve);
		ep.endpoint.postMessage({
			id,
			...msg,
			markerID: ep.rootMarkerID
		}, transfer);
	});
}
const hex = [];
const alphabet = "0123456789abcdef";
for (let i = 0; i < 256; i++) hex[i] = alphabet[i >> 4 & 15] + alphabet[i & 15];
let step = 0;
let buffer = "";
function randomId() {
	let i = 0;
	if (!buffer || step + 16 > 512) for (buffer = "", step = 0; i < 256; ++i) buffer += hex[Math.random() * 256 | 0];
	return buffer.substring(step, ++step + 16);
}

// node_modules/abslink/adapters/w3c.js
function createWrapper(channel, messageable) {
	const listeners = /* @__PURE__ */ new WeakMap();
	channel.start?.();
	messageable.start?.();
	return {
		on(event, listener) {
			const unwrapped = (event) => listener(event.data);
			if ("addEventListener" in channel) channel.addEventListener(event, unwrapped);
			else if ("addListener" in channel) channel.addListener(event, unwrapped);
			else channel.on(event, unwrapped);
			listeners.set(listener, unwrapped);
		},
		off(event, listener) {
			const unwrapped = listeners.get(listener);
			if ("removeEventListener" in channel) channel.removeEventListener(event, unwrapped);
			else if ("removeListener" in channel) channel.removeListener(event, unwrapped);
			else channel.off(event, unwrapped);
			listeners.delete(listener);
		},
		postMessage(message, transfer = []) {
			messageable.postMessage(message, transfer);
		}
	};
}
function expose(obj, channel = globalThis, messageable = channel) {
	return expose$1(obj, createWrapper(channel, messageable));
}

// node_modules/jassub/dist/worker/color-conversions.js
const LIBASS_YCBCR_MATRIX = [
	"BT.601 TV",
	void 0,
	void 0,
	"BT.601 TV",
	"BT.601 PC",
	"BT.709 TV",
	"BT.709 PC",
	"SMPTE240M TV",
	"SMPTE240M PC",
	"FCC TV",
	"FCC PC"
];
const WEB_MATRIX_COEFFICIENTS = {
	bt709: "BT.709",
	bt470bg: "BT.601",
	smpte170m: "BT.601",
	"bt2020-ncl": "BT.2020"
};
const IDENTITY_MATRIX = new Float32Array([
	1,
	0,
	0,
	0,
	1,
	0,
	0,
	0,
	1,
	0,
	0,
	0
]);
const COLOR_CONVERSIONS = {
	"BT.601 TV": {
		"BT.709 TV": [
			1.0864,
			.096546,
			-.014106,
			-.072349,
			.845052,
			-.027694,
			-.014051,
			.058402,
			1.0418,
			0,
			0,
			0
		],
		"BT.709 PC": [
			.948465,
			.078946,
			-.018254,
			-.075064,
			.73081,
			-.035837,
			-.014578,
			.049067,
			.912915,
			.062745,
			.062745,
			.062745
		],
		"BT.601 PC": [
			.872569,
			-.005863,
			-.005863,
			-.01151,
			.866922,
			-.01151,
			-.002235,
			-.002235,
			.876196,
			.062745,
			.062745,
			.062745
		],
		"BT.2020 TV": [
			1.0363,
			.041089,
			-.01846,
			-.030397,
			.880729,
			-.03624,
			-.005903,
			.078182,
			1.0547,
			0,
			0,
			0
		],
		"BT.2020 PC": [
			.904456,
			.030232,
			-.022078,
			-.038211,
			.76215,
			-.043344,
			-.007421,
			.066442,
			.924246,
			.062745,
			.062745,
			.062745
		]
	},
	"BT.601 PC": {
		"BT.709 TV": [
			1.244521,
			.117679,
			-.008287,
			-.067105,
			.977257,
			-.01627,
			-.013032,
			.069448,
			1.188941,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.709 PC": [
			1.0864,
			.096546,
			-.014106,
			-.072349,
			.845052,
			-.027694,
			-.014051,
			.058402,
			1.0418,
			0,
			0,
			0
		],
		"BT.601 TV": [
			1.146164,
			.007771,
			.007771,
			.015257,
			1.153649,
			.015257,
			.002963,
			.002963,
			1.141356,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.2020 TV": [
			1.187488,
			.054547,
			-.013243,
			-.019347,
			1.017872,
			-.025999,
			-.003757,
			.091964,
			1.203626,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.2020 PC": [
			1.0363,
			.041089,
			-.01846,
			-.030397,
			.880729,
			-.03624,
			-.005903,
			.078182,
			1.0547,
			0,
			0,
			0
		]
	},
	"BT.709 TV": {
		"BT.709 PC": [
			.874263,
			-.004169,
			-.004169,
			-.014024,
			.864408,
			-.014024,
			-.001416,
			-.001416,
			.877016,
			.062745,
			.062745,
			.062745
		],
		"BT.601 TV": [
			.9136,
			-.10504,
			.009578,
			.078478,
			1.172167,
			.032222,
			.007922,
			-.067127,
			.9582,
			0,
			0,
			0
		],
		"BT.601 PC": [
			.798366,
			-.096439,
			.004245,
			.054914,
			1.015645,
			.014281,
			.005544,
			-.060382,
			.840297,
			.062745,
			.062745,
			.062745
		],
		"BT.2020 TV": [
			.9499,
			-.054223,
			-.002956,
			.045506,
			1.038105,
			-.009944,
			.004594,
			.016118,
			1.0129,
			0,
			0,
			0
		],
		"BT.2020 PC": [
			.830253,
			-.0518,
			-.006765,
			.02595,
			.897881,
			-.022759,
			.00262,
			.012743,
			.888347,
			.062745,
			.062745,
			.062745
		]
	},
	"BT.709 PC": {
		"BT.709 TV": [
			1.143918,
			.005526,
			.005526,
			.018589,
			1.156981,
			.018589,
			.001877,
			.001877,
			1.140269,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.601 TV": [
			1.045561,
			-.114051,
			.016429,
			.107927,
			1.352975,
			.05527,
			.010895,
			-.07454,
			1.092685,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.601 PC": [
			.9136,
			-.10504,
			.009578,
			.078478,
			1.172167,
			.032222,
			.007922,
			-.067127,
			.9582,
			0,
			0,
			0
		],
		"BT.2020 TV": [
			1.086885,
			-.056202,
			.002161,
			.070392,
			1.20036,
			.007268,
			.007106,
			.020226,
			1.154955,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.2020 PC": [
			.9499,
			-.054223,
			-.002956,
			.045506,
			1.038105,
			-.009944,
			.004594,
			.016118,
			1.0129,
			0,
			0,
			0
		]
	},
	"BT.2020 TV": {
		"BT.709 TV": [
			1.0501,
			.054794,
			.003602,
			-.046071,
			.960743,
			.009298,
			-.004029,
			-.015537,
			.9871,
			0,
			0,
			0
		],
		"BT.709 PC": [
			.91729,
			.042982,
			-.001986,
			-.053764,
			.830653,
			-.005127,
			-.004702,
			-.014811,
			.865937,
			.062745,
			.062745,
			.062745
		],
		"BT.601 TV": [
			.9637,
			-.046316,
			.015276,
			.03338,
			1.130366,
			.039424,
			.00292,
			-.08405,
			.9453,
			0,
			0,
			0
		],
		"BT.601 PC": [
			.841393,
			-.045837,
			.008268,
			.016028,
			.979655,
			.021338,
			.001402,
			-.074995,
			.829218,
			.062745,
			.062745,
			.062745
		],
		"BT.2020 PC": [
			.87328,
			-.005151,
			-.005151,
			-.013294,
			.865137,
			-.013294,
			-.001163,
			-.001163,
			.877269,
			.062745,
			.062745,
			.062745
		]
	},
	"BT.2020 PC": {
		"BT.709 TV": [
			1.202254,
			.069205,
			.010929,
			-.034825,
			1.111325,
			.028206,
			-.003046,
			-.016146,
			1.125249,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.709 PC": [
			1.0501,
			.054794,
			.003602,
			-.046071,
			.960743,
			.009298,
			-.004029,
			-.015537,
			.9871,
			0,
			0,
			0
		],
		"BT.601 TV": [
			1.103897,
			-.045898,
			.024217,
			.055622,
			1.304422,
			.062502,
			.004865,
			-.09414,
			1.077664,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.601 PC": [
			.9637,
			-.046316,
			.015276,
			.03338,
			1.130366,
			.039424,
			.00292,
			-.08405,
			.9453,
			0,
			0,
			0
		],
		"BT.2020 TV": [
			1.145221,
			.006828,
			.006828,
			.017622,
			1.156015,
			.017622,
			.001541,
			.001541,
			1.139934,
			-.073059,
			-.073059,
			-.073059
		]
	},
	"FCC TV": {
		"BT.709 TV": [
			1.0874,
			.097509,
			-.012742,
			-.073666,
			.849372,
			-.025058,
			-.013734,
			.053119,
			1.0378,
			0,
			0,
			0
		],
		"BT.709 PC": [
			.949324,
			.079773,
			-.017075,
			-.076279,
			.734546,
			-.033581,
			-.014221,
			.044505,
			.909479,
			.062745,
			.062745,
			.062745
		],
		"BT.601 TV": [
			1.001,
			932e-6,
			.001348,
			-843e-6,
			1.005025,
			.002652,
			-157e-6,
			-.005957,
			.996,
			0,
			0,
			0
		],
		"BT.601 PC": [
			.873427,
			-.005063,
			-.004698,
			-.012309,
			.871277,
			-.009239,
			-.002295,
			-.00739,
			.872761,
			.062745,
			.062745,
			.062745
		],
		"BT.2020 TV": [
			1.0373,
			.042057,
			-.01709,
			-.031439,
			.885327,
			-.03361,
			-.005861,
			.072615,
			1.0507,
			0,
			0,
			0
		],
		"BT.2020 PC": [
			.905315,
			.031062,
			-.020895,
			-.039185,
			.766131,
			-.041093,
			-.007306,
			.061631,
			.920811,
			.062745,
			.062745,
			.062745
		]
	},
	"FCC PC": {
		"BT.709 TV": [
			1.245686,
			.118801,
			-.006708,
			-.068526,
			.982253,
			-.013192,
			-.012776,
			.063329,
			1.184283,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.709 PC": [
			1.0874,
			.097509,
			-.012742,
			-.073666,
			.849372,
			-.025058,
			-.013734,
			.053119,
			1.0378,
			0,
			0,
			0
		],
		"BT.601 TV": [
			1.147328,
			.008859,
			.009332,
			.014375,
			1.159448,
			.018353,
			.00268,
			-.003923,
			1.136698,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.601 PC": [
			1.001,
			932e-6,
			.001348,
			-843e-6,
			1.005025,
			.002652,
			-157e-6,
			-.005957,
			.996,
			0,
			0,
			0
		],
		"BT.2020 TV": [
			1.188652,
			.055675,
			-.011658,
			-.020455,
			1.023185,
			-.022927,
			-.003814,
			.085524,
			1.198968,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.2020 PC": [
			1.0373,
			.042057,
			-.01709,
			-.031439,
			.885327,
			-.03361,
			-.005861,
			.072615,
			1.0507,
			0,
			0,
			0
		]
	},
	"SMPTE240M TV": {
		"BT.709 TV": [
			.9994,
			-314e-6,
			-.003437,
			534e-6,
			.981134,
			-.011363,
			66e-6,
			.01918,
			1.0148,
			0,
			0,
			0
		],
		"BT.709 PC": [
			.873747,
			-.004432,
			-.007176,
			-.013276,
			.848114,
			-.023727,
			-.001648,
			.015142,
			.889726,
			.062745,
			.062745,
			.062745
		],
		"BT.601 TV": [
			.913,
			-.105114,
			.006269,
			.077395,
			1.150759,
			.020731,
			.009605,
			-.045646,
			.973,
			0,
			0,
			0
		],
		"BT.601 PC": [
			.797851,
			-.096492,
			.00135,
			.054241,
			.997118,
			.004465,
			.006732,
			-.041802,
			.853008,
			.062745,
			.062745,
			.062745
		],
		"BT.2020 TV": [
			.9493,
			-.054572,
			-.006432,
			.045102,
			1.018308,
			-.021268,
			.005598,
			.036264,
			1.0277,
			0,
			0,
			0
		],
		"BT.2020 PC": [
			.829738,
			-.052094,
			-.009807,
			.025874,
			.880769,
			-.032428,
			.003211,
			.030149,
			.901058,
			.062745,
			.062745,
			.062745
		]
	},
	"SMPTE240M PC": {
		"BT.709 TV": [
			1.14322,
			.005153,
			.001598,
			.018827,
			1.135135,
			.005283,
			.002337,
			.024095,
			1.157502,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.709 PC": [
			.9994,
			-314e-6,
			-.003437,
			534e-6,
			.981134,
			-.011363,
			66e-6,
			.01918,
			1.0148,
			0,
			0,
			0
		],
		"BT.601 TV": [
			1.044863,
			-.114151,
			.012647,
			.106325,
			1.328236,
			.041819,
			.013196,
			-.049701,
			1.109917,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.601 PC": [
			.913,
			-.105114,
			.006269,
			.077395,
			1.150759,
			.020731,
			.009605,
			-.045646,
			.973,
			0,
			0,
			0
		],
		"BT.2020 TV": [
			1.086186,
			-.056614,
			-.001812,
			.069564,
			1.177454,
			-.005992,
			.008633,
			.043544,
			1.172188,
			-.073059,
			-.073059,
			-.073059
		],
		"BT.2020 PC": [
			.9493,
			-.054572,
			-.006432,
			.045102,
			1.018308,
			-.021268,
			.005598,
			.036264,
			1.0277,
			0,
			0,
			0
		]
	}
};

// node_modules/jassub/dist/worker/renderers/canvas-base.js
function findSpot(segments, w, h, width, height, spot) {
	let bestY = height - h + 1;
	const count = segments.length;
	for (let i = 0; i < count; i++) {
		const segment = segments[i];
		const end = segment.x + w;
		if (end > width) break;
		if (segment.y >= bestY) continue;
		let y = segment.y;
		for (let j = i + 1; j < count; j++) {
			const next = segments[j];
			if (next.x >= end) break;
			if (next.y > y) {
				y = next.y;
				if (y >= bestY) break;
			}
		}
		if (y < bestY) {
			bestY = y;
			spot.index = i;
			spot.y = y;
		}
	}
	return bestY <= height - h;
}
function addSegment(segments, { index, y }, w, h) {
	const x = segments[index].x;
	const end = x + w;
	const top = y + h;
	let last = index;
	while (last < segments.length && segments[last].x + segments[last].w <= end) last++;
	if (last < segments.length && segments[last].x < end) {
		const partial = segments[last];
		partial.w -= end - partial.x;
		partial.x = end;
	}
	segments.splice(index, last - index, {
		x,
		y: top,
		w
	});
	if (index + 1 < segments.length && segments[index + 1].y === top) {
		segments[index].w += segments[index + 1].w;
		segments.splice(index + 1, 1);
	}
	if (index > 0 && segments[index - 1].y === top) {
		segments[index - 1].w += segments[index].w;
		segments.splice(index, 1);
	}
	return x;
}
var CanvasRendererBase = class {
	canvas;
	_scheduledResize;
	colorMatrix = IDENTITY_MATRIX;
	constructor(canvas) {
		this.canvas = canvas;
	}
	static isSupported(canvas) {
		try {
			return new this(canvas);
		} catch (e) {}
	}
	resizeCanvas(width, height) {
		this._scheduledResize = !width || !height || this.canvas.width === width && this.canvas.height === height ? void 0 : {
			width,
			height
		};
	}
	applyScheduledResize() {
		if (!this._scheduledResize) return;
		const resize = this._scheduledResize;
		this._scheduledResize = void 0;
		this.canvas.width = resize.width;
		this.canvas.height = resize.height;
		return resize;
	}
	packAtlas(items, width, padding = 0, anyPage = false, height = width) {
		const placed = /* @__PURE__ */ new Map();
		const pages = [];
		const spot = {
			index: 0,
			y: 0
		};
		width += padding;
		height += padding;
		for (const item of items) {
			const { img, sourceKey } = item;
			const cached = sourceKey && placed.get(sourceKey);
			if (cached) {
				item.x = cached.x;
				item.y = cached.y;
				item.layer = cached.layer;
				continue;
			}
			const w = (item.packW ?? img.w) + padding;
			const h = img.h + padding;
			let layer = anyPage ? 0 : Math.max(0, pages.length - 1);
			while (layer < pages.length && !findSpot(pages[layer], w, h, width, height, spot)) layer++;
			if (layer === pages.length) {
				pages.push([{
					x: 0,
					y: 0,
					w: width
				}]);
				if (!anyPage) placed.clear();
				spot.index = 0;
				spot.y = 0;
			}
			item.x = addSegment(pages[layer], spot, w, h);
			item.y = spot.y;
			item.layer = layer;
			if (sourceKey) placed.set(sourceKey, item);
		}
		return pages.length;
	}
	destroy() {}
};

// node_modules/jassub/dist/worker/renderers/2d-renderer.js
const clamp = (v) => v < 0 ? 0 : v > 1 ? 255 : Math.round(v * 255);
const CTX_OPTS = {
	alpha: true,
	desynchronized: false,
	willReadFrequently: false
};
const MIN_PAGE_SIZE = 1024;
var Canvas2DRenderer = class extends CanvasRendererBase {
	ctx;
	bufferCtx;
	bufferCanvas = new OffscreenCanvas(MIN_PAGE_SIZE, MIN_PAGE_SIZE);
	colorTable = /* @__PURE__ */ new Uint32Array(256);
	pagePixels = new Uint32Array(MIN_PAGE_SIZE * MIN_PAGE_SIZE);
	pageImageData = new ImageData(new Uint8ClampedArray(this.pagePixels.buffer), MIN_PAGE_SIZE, MIN_PAGE_SIZE);
	constructor(canvas) {
		super(canvas);
		const ctx = canvas.getContext("2d", CTX_OPTS);
		const bufferCtx = this.bufferCanvas.getContext("2d", CTX_OPTS);
		if (!ctx || !bufferCtx) throw new Error("Could not get 2D context");
		this.ctx = ctx;
		this.bufferCtx = bufferCtx;
		this.ctx.imageSmoothingEnabled = false;
	}
	setColorConversion(matrix) {
		this.colorMatrix = matrix;
	}
	render(images, heap) {
		if (this.applyScheduledResize()) this.ctx.imageSmoothingEnabled = false;
		this.ctx.clearRect(0, 0, this.canvas.width, this.canvas.height);
		const items = [];
		let maxWidth = 0;
		let maxHeight = 0;
		for (const img of images) {
			items.push({
				img,
				sourceKey: 0,
				x: 0,
				y: 0,
				layer: 0
			});
			maxWidth = Math.max(maxWidth, img.w);
			maxHeight = Math.max(maxHeight, img.h);
		}
		const canvas = this.bufferCanvas;
		if (maxWidth > canvas.width || maxHeight > canvas.height) {
			if (maxWidth > canvas.width) canvas.width = maxWidth;
			if (maxHeight > canvas.height) canvas.height = maxHeight;
			this.pagePixels = new Uint32Array(canvas.width * canvas.height);
			this.pageImageData = new ImageData(new Uint8ClampedArray(this.pagePixels.buffer), canvas.width, canvas.height);
		}
		const { width, height } = canvas;
		const pixels = this.pagePixels;
		const table = this.colorTable;
		const words = self.HEAPU32RAW;
		const m = this.colorMatrix;
		const pageCount = this.packAtlas(items, width, 0, false, height);
		for (let page = 0, start = 0; page < pageCount; page++) {
			let end = start;
			let drawWidth = 0;
			let drawHeight = 0;
			for (; end < items.length && items[end].layer === page; end++) {
				const { img, x, y } = items[end];
				const { w, h, stride } = img;
				const r = (img.color >>> 24 & 255) / 255;
				const g = (img.color >>> 16 & 255) / 255;
				const bl = (img.color >>> 8 & 255) / 255;
				const cr = clamp(m[0] * r + m[3] * g + m[6] * bl + m[9]);
				const cg = clamp(m[1] * r + m[4] * g + m[7] * bl + m[10]);
				const color = clamp(m[2] * r + m[5] * g + m[8] * bl + m[11]) << 16 | cg << 8 | cr;
				const alpha = (255 - (img.color & 255)) / 255;
				for (let k = 1; k < 256; k++) table[k] = Math.round(alpha * k) << 24 | color;
				const offset = y * width + x;
				for (let row = 0, pos = img.bitmap, out = offset; row < h; row++, pos += stride, out += width) {
					const head = Math.min(-pos & 3, w);
					const tail = head + (w - head & -4);
					for (let column = 0; column < head; column++) pixels[out + column] = table[heap[pos + column]];
					for (let word = pos + head >>> 2, last = pos + tail >>> 2, o = out + head; word < last; word++, o += 4) {
						const value = words[word];
						pixels[o] = table[value & 255];
						pixels[o + 1] = table[value >>> 8 & 255];
						pixels[o + 2] = table[value >>> 16 & 255];
						pixels[o + 3] = table[value >>> 24];
					}
					for (let column = tail; column < w; column++) pixels[out + column] = table[heap[pos + column]];
				}
				drawWidth = Math.max(drawWidth, x + w);
				drawHeight = Math.max(drawHeight, y + h);
			}
			this.bufferCtx.putImageData(this.pageImageData, 0, 0, 0, 0, drawWidth, drawHeight);
			for (let i = start; i < end; i++) {
				const { img, x, y } = items[i];
				this.ctx.drawImage(canvas, x, y, img.w, img.h, img.dst_x, img.dst_y, img.w, img.h);
			}
			start = end;
		}
	}
	destroy() {
		this.ctx = this.bufferCtx = this.bufferCanvas = null;
	}
};

// node_modules/jassub/dist/worker/renderers/webgl-base.js
const ATLAS_IDLE_MS = 2e4;
function atlasPosition(x, y, layer) {
	return (layer * 16384 + y) * 16384 + x;
}
var WebGLRendererBase = class extends CanvasRendererBase {
	gl;
	program;
	u_resolution = null;
	u_colorMatrix = null;
	u_colorOffset = null;
	ctrl = new AbortController();
	constructor(canvas) {
		super(canvas);
		canvas.addEventListener("webglcontextlost", (e) => {
			e.preventDefault();
			this.gl = null;
		}, this.ctrl);
		canvas.addEventListener("webglcontextrestored", () => this._initGL(), this.ctrl);
	}
	createProgram(vertexSource, fragmentSource) {
		const vertexShader = this.createShader(this.gl.VERTEX_SHADER, vertexSource);
		const fragmentShader = this.createShader(this.gl.FRAGMENT_SHADER, fragmentSource);
		const program = this.gl.createProgram();
		if (!program) throw new Error("Failed to create program");
		this.gl.attachShader(program, vertexShader);
		this.gl.attachShader(program, fragmentShader);
		this.gl.linkProgram(program);
		if (!this.gl.getProgramParameter(program, this.gl.LINK_STATUS)) {
			const info = this.gl.getProgramInfoLog(program);
			this.gl.deleteProgram(program);
			throw new Error("Failed to link program: " + info);
		}
		this.gl.deleteShader(vertexShader);
		this.gl.deleteShader(fragmentShader);
		this.program = program;
	}
	createShader(type, source) {
		const shader = this.gl.createShader(type);
		if (!shader) throw new Error("Failed to create shader");
		this.gl.shaderSource(shader, source);
		this.gl.compileShader(shader);
		if (!this.gl.getShaderParameter(shader, this.gl.COMPILE_STATUS)) {
			const info = this.gl.getShaderInfoLog(shader);
			this.gl.deleteShader(shader);
			throw new Error("Failed to compile shader: " + info);
		}
		return shader;
	}
	setColorConversion(matrix) {
		this.colorMatrix = matrix;
		if (!this.gl) return;
		this.gl.uniformMatrix3fv(this.u_colorMatrix, false, matrix.subarray(0, 9));
		this.gl.uniform3fv(this.u_colorOffset, matrix.subarray(9));
	}
	beginFrame(images) {
		const resize = this.applyScheduledResize();
		if (resize) {
			this.gl.viewport(0, 0, resize.width, resize.height);
			this.gl.uniform2f(this.u_resolution, resize.width, resize.height);
		}
		this.gl.clear(this.gl.COLOR_BUFFER_BIT);
		if (images.length === 0) {
			this.gl.flush();
			return false;
		}
		return true;
	}
	applyCommonState(textureUniform) {
		this.gl.enable(this.gl.BLEND);
		this.gl.blendFunc(this.gl.ONE, this.gl.ONE_MINUS_SRC_ALPHA);
		this.gl.useProgram(this.program);
		this.gl.uniform1i(textureUniform, 0);
		this.setColorConversion(this.colorMatrix);
		this.gl.pixelStorei(this.gl.UNPACK_ALIGNMENT, 1);
		this.gl.clearColor(0, 0, 0, 0);
		this.gl.activeTexture(this.gl.TEXTURE0);
		this.gl.viewport(0, 0, this.canvas.width, this.canvas.height);
		this.gl.uniform2f(this.u_resolution, this.canvas.width, this.canvas.height);
	}
};

// node_modules/jassub/dist/worker/renderers/webgl1-renderer.js
const VERTEX_SHADER$1 = `
precision highp float;

// Quad position attribute (0,0), (1,0), (0,1), (1,0), (1,1), (0,1)
attribute vec2 a_quadPos;

uniform vec2 u_resolution;
uniform vec2 u_atlasSize;

// Per-image attributes
attribute vec4 a_destRect;  // x, y, w, h
attribute vec2 a_srcXY;     // atlas x, y
attribute vec4 a_color;     // r, g, b, a

varying highp vec2 v_quadPos;
varying highp vec2 v_srcUV;
varying highp vec2 v_sizeUV;
varying mediump vec4 v_color;

void main() {
  vec2 pixelPos = a_destRect.xy + a_quadPos * a_destRect.zw;
  vec2 clipPos = (pixelPos / u_resolution) * 2.0 - 1.0;
  clipPos.y = -clipPos.y;

  gl_Position = vec4(clipPos, 0.0, 1.0);
  v_quadPos = a_quadPos;
  v_srcUV = a_srcXY / u_atlasSize;
  v_sizeUV = a_destRect.zw / u_atlasSize;
  v_color = a_color;
}
`;
const FRAGMENT_SHADER$1 = `
#ifdef GL_FRAGMENT_PRECISION_HIGH
#define PRECISION highp
#else
#define PRECISION mediump
#endif

precision PRECISION float;

uniform sampler2D u_tex;
uniform mat3 u_colorMatrix;
uniform vec3 u_colorOffset;

varying PRECISION vec2 v_quadPos;
varying PRECISION vec2 v_srcUV;
varying PRECISION vec2 v_sizeUV;
varying mediump vec4 v_color;

void main() {
  // The alpha channel contains the mask.
  float mask = texture2D(u_tex, v_srcUV + v_quadPos * v_sizeUV).a;

  // Convert to the color space of the video (identity if no conversion needed)
  vec3 correctedColor = clamp(u_colorMatrix * v_color.rgb + u_colorOffset, 0.0, 1.0);

  // libass color alpha: 0 = opaque, 255 = transparent (inverted)
  float colorAlpha = 1.0 - v_color.a;

  // Final alpha = colorAlpha * mask
  float a = colorAlpha * mask;

  // Premultiplied alpha output
  gl_FragColor = vec4(correctedColor * a, a);
}
`;
const INITIAL_INSTANCES$1 = 256;
const ATLAS_ROUND$1 = 64;
const MAX_ATLAS_PAGES = 64;
const MAX_ATLAS_BYTES = 268435456;
const IMAGE_FLOATS = 10;
const IMAGE_BYTES = 40;
const VERTEX_FLOATS = 12;
const VERTEX_BYTES = 48;
const QUAD_POSITIONS = new Float32Array([
	0,
	0,
	1,
	0,
	0,
	1,
	1,
	0,
	1,
	1,
	0,
	1
]);
var WebGL1Renderer = class extends WebGLRendererBase {
	maxAtlasSize = 0;
	atlasPadding = 0;
	instancedArraysExt = null;
	u_tex = null;
	u_atlasSize = null;
	a_quadPos = -1;
	a_destRect = -1;
	a_srcXY = -1;
	a_color = -1;
	quadPosBuffer;
	instanceBuffer;
	instanceData = /* @__PURE__ */ new Float32Array(0);
	instanceCapacity = 0;
	instanceStride = 0;
	atlasPages = [];
	atlasFullAt = 0;
	atlasSize = 0;
	maxTextureSize = 0;
	uploadCache = /* @__PURE__ */ new Map();
	copyData = /* @__PURE__ */ new Uint8Array(0);
	constructor(canvas) {
		super(canvas);
		try {
			this._initGL();
		} catch (e) {
			this.destroy();
			throw e;
		}
	}
	_initGL() {
		const gl = this.canvas.getContext("webgl", {
			alpha: true,
			premultipliedAlpha: true,
			antialias: false,
			depth: false,
			preserveDrawingBuffer: false,
			stencil: false,
			desynchronized: false,
			powerPreference: "default"
		});
		if (!gl) throw new Error("Could not get WebGL context");
		this.gl = gl;
		const highp = !!gl.getShaderPrecisionFormat(gl.FRAGMENT_SHADER, gl.HIGH_FLOAT)?.precision;
		this.atlasPages = [];
		this.atlasSize = 0;
		this.uploadCache.clear();
		this.maxTextureSize = gl.getParameter(gl.MAX_TEXTURE_SIZE);
		this.instancedArraysExt = this.gl.getExtension("ANGLE_instanced_arrays");
		this.createProgram(VERTEX_SHADER$1, FRAGMENT_SHADER$1);
		const mediumpBits = gl.getShaderPrecisionFormat(gl.FRAGMENT_SHADER, gl.MEDIUM_FLOAT)?.precision ?? 10;
		this.maxAtlasSize = highp ? Math.min(this.maxTextureSize, Math.floor(Math.sqrt(MAX_ATLAS_BYTES / MAX_ATLAS_PAGES))) : Math.min(this.maxTextureSize, 2 ** Math.max(6, mediumpBits - 1));
		this.atlasPadding = highp ? 0 : 1;
		this.u_resolution = this.gl.getUniformLocation(this.program, "u_resolution");
		this.u_tex = this.gl.getUniformLocation(this.program, "u_tex");
		this.u_colorMatrix = this.gl.getUniformLocation(this.program, "u_colorMatrix");
		this.u_colorOffset = this.gl.getUniformLocation(this.program, "u_colorOffset");
		this.u_atlasSize = this.gl.getUniformLocation(this.program, "u_atlasSize");
		this.a_quadPos = this.gl.getAttribLocation(this.program, "a_quadPos");
		this.a_destRect = this.gl.getAttribLocation(this.program, "a_destRect");
		this.a_srcXY = this.gl.getAttribLocation(this.program, "a_srcXY");
		this.a_color = this.gl.getAttribLocation(this.program, "a_color");
		this.quadPosBuffer = this.gl.createBuffer();
		this.gl.bindBuffer(this.gl.ARRAY_BUFFER, this.quadPosBuffer);
		this.gl.bufferData(this.gl.ARRAY_BUFFER, QUAD_POSITIONS, this.gl.STATIC_DRAW);
		this.instanceBuffer = this.gl.createBuffer();
		this.instanceCapacity = 0;
		const stride = this.instancedArraysExt ? IMAGE_FLOATS : 72;
		this.ensureInstanceCapacity(INITIAL_INSTANCES$1, stride);
		this.gl.bindBuffer(this.gl.ARRAY_BUFFER, this.instanceBuffer);
		if (this.instancedArraysExt) {
			this.vertexAttrib(this.a_destRect, 4, IMAGE_BYTES, 0, 1);
			this.vertexAttrib(this.a_srcXY, 2, IMAGE_BYTES, 16, 1);
			this.vertexAttrib(this.a_color, 4, IMAGE_BYTES, 24, 1);
			this.gl.bindBuffer(this.gl.ARRAY_BUFFER, this.quadPosBuffer);
			this.vertexAttrib(this.a_quadPos, 2, 0, 0);
		} else {
			this.vertexAttrib(this.a_quadPos, 2, VERTEX_BYTES, 0);
			this.vertexAttrib(this.a_destRect, 4, VERTEX_BYTES, 8);
			this.vertexAttrib(this.a_srcXY, 2, VERTEX_BYTES, 24);
			this.vertexAttrib(this.a_color, 4, VERTEX_BYTES, 32);
		}
		this.applyCommonState(this.u_tex);
		this.gl.uniform2f(this.u_atlasSize, 1, 1);
	}
	vertexAttrib(location, size, stride, offset, divisor = 0) {
		this.gl.enableVertexAttribArray(location);
		this.gl.vertexAttribPointer(location, size, this.gl.FLOAT, false, stride, offset);
		if (divisor) this.instancedArraysExt?.vertexAttribDivisorANGLE(location, divisor);
	}
	ensureInstanceCapacity(count, stride) {
		if (count <= this.instanceCapacity) return;
		this.instanceCapacity = Math.max(count, this.instanceCapacity * 2, INITIAL_INSTANCES$1);
		this.instanceStride = stride;
		this.instanceData = new Float32Array(this.instanceCapacity * stride);
		this.gl.bindBuffer(this.gl.ARRAY_BUFFER, this.instanceBuffer);
		this.gl.bufferData(this.gl.ARRAY_BUFFER, this.instanceData.byteLength, this.gl.DYNAMIC_DRAW);
	}
	writeImage(offset, img, x, y) {
		const data = this.instanceData;
		data[offset] = img.dst_x;
		data[offset + 1] = img.dst_y;
		data[offset + 2] = img.w;
		data[offset + 3] = img.h;
		data[offset + 4] = x;
		data[offset + 5] = y;
		data[offset + 6] = (img.color >>> 24 & 255) / 255;
		data[offset + 7] = (img.color >>> 16 & 255) / 255;
		data[offset + 8] = (img.color >>> 8 & 255) / 255;
		data[offset + 9] = (img.color & 255) / 255;
	}
	createAtlasPage(size) {
		const texture = this.gl.createTexture();
		this.gl.bindTexture(this.gl.TEXTURE_2D, texture);
		this.gl.texImage2D(this.gl.TEXTURE_2D, 0, this.gl.ALPHA, size, size, 0, this.gl.ALPHA, this.gl.UNSIGNED_BYTE, null);
		this.gl.texParameteri(this.gl.TEXTURE_2D, this.gl.TEXTURE_MIN_FILTER, this.gl.NEAREST);
		this.gl.texParameteri(this.gl.TEXTURE_2D, this.gl.TEXTURE_MAG_FILTER, this.gl.NEAREST);
		this.gl.texParameteri(this.gl.TEXTURE_2D, this.gl.TEXTURE_WRAP_S, this.gl.CLAMP_TO_EDGE);
		this.gl.texParameteri(this.gl.TEXTURE_2D, this.gl.TEXTURE_WRAP_T, this.gl.CLAMP_TO_EDGE);
		return texture;
	}
	ensureAtlas(size, pages) {
		if (this.atlasSize !== size) {
			for (const page of this.atlasPages) this.gl.deleteTexture(page);
			this.atlasPages = [];
			this.atlasSize = size;
			this.uploadCache.clear();
		}
		while (this.atlasPages.length < pages) this.atlasPages.push(this.createAtlasPage(size));
		const now = performance.now();
		if (pages === this.atlasPages.length) this.atlasFullAt = now;
		else if (now - this.atlasFullAt > 2e4) for (const page of this.atlasPages.splice(pages)) this.gl.deleteTexture(page);
	}
	render(images, heap) {
		if (!this.gl || !this.beginFrame(images)) return;
		const items = [];
		let maxDimension = 0;
		let totalArea = 0;
		for (const img of images) {
			if (img.w > this.maxTextureSize || img.h > this.maxTextureSize) continue;
			const uploadStrided = img.stride >= img.w && img.stride <= this.maxTextureSize && img.bitmap + img.stride * img.h <= heap.length;
			const packW = uploadStrided ? img.stride : img.w;
			items.push({
				img,
				packW,
				uploadStrided,
				x: 0,
				y: 0,
				layer: 0,
				sourceKey: img.cache_id && `${img.cache_id}:${img.bitmap}:${img.w}:${img.h}:${img.stride}`
			});
			maxDimension = Math.max(maxDimension, packW, img.h);
			totalArea += packW * img.h;
		}
		if (items.length === 0) {
			this.gl.flush();
			return;
		}
		const requestedSize = Math.max(ATLAS_ROUND$1, Math.ceil(Math.max(maxDimension, Math.ceil(Math.sqrt(totalArea))) / ATLAS_ROUND$1) * ATLAS_ROUND$1);
		let size = Math.min(this.maxTextureSize, Math.max(this.atlasSize, requestedSize), Math.max(this.maxAtlasSize, maxDimension));
		let pageCount = this.packAtlas(items, size, this.atlasPadding);
		if (pageCount > MAX_ATLAS_PAGES && size < this.maxAtlasSize) {
			size = this.maxAtlasSize;
			pageCount = this.packAtlas(items, size, this.atlasPadding);
		}
		const maxBytes = 128 * this.canvas.width * this.canvas.height;
		if (pageCount > MAX_ATLAS_PAGES || pageCount > 1 && size * size * pageCount > maxBytes) {
			console.warn("JASSUB: frame exceeds WebGL1 atlas capacity");
			this.gl.flush();
			return;
		}
		this.gl.finish();
		this.ensureAtlas(size, pageCount);
		this.ensureInstanceCapacity(items.length, this.instanceStride);
		const oldCache = this.uploadCache;
		this.uploadCache = /* @__PURE__ */ new Map();
		const pageItems = Array.from({ length: pageCount }, () => []);
		for (const item of items) pageItems[item.layer].push(item);
		for (let pageIndex = 0; pageIndex < pageCount; pageIndex++) {
			const page = pageItems[pageIndex];
			if (!page.length) continue;
			this.gl.bindTexture(this.gl.TEXTURE_2D, this.atlasPages[pageIndex]);
			for (const { img, x, y, layer, sourceKey, packW, uploadStrided } of page) {
				if (sourceKey) {
					const position = atlasPosition(x, y, layer);
					const cached = oldCache.get(sourceKey) === position || this.uploadCache.get(sourceKey) === position;
					this.uploadCache.set(sourceKey, position);
					if (cached) continue;
				}
				if (uploadStrided) this.gl.texSubImage2D(this.gl.TEXTURE_2D, 0, x, y, packW, img.h, this.gl.ALPHA, this.gl.UNSIGNED_BYTE, heap.subarray(img.bitmap, img.bitmap + img.stride * img.h));
				else {
					const length = img.w * img.h;
					if (length > this.copyData.length) this.copyData = new Uint8Array(length);
					const sourceView = heap.subarray(img.bitmap, img.bitmap + img.stride * img.h);
					for (let y = 0; y < img.h; y++) {
						const srcOffset = y * img.stride;
						this.copyData.set(sourceView.subarray(srcOffset, srcOffset + img.w), y * img.w);
					}
					this.gl.texSubImage2D(this.gl.TEXTURE_2D, 0, x, y, img.w, img.h, this.gl.ALPHA, this.gl.UNSIGNED_BYTE, this.copyData.subarray(0, length));
				}
			}
		}
		for (let pageIndex = 0; pageIndex < pageCount; pageIndex++) {
			const page = pageItems[pageIndex];
			if (!page.length) continue;
			for (let i = 0; i < page.length; i++) {
				const { img, x, y } = page[i];
				if (this.instancedArraysExt) this.writeImage(i * IMAGE_FLOATS, img, x, y);
				else for (let v = 0; v < 6; v++) {
					const o = (i * 6 + v) * VERTEX_FLOATS;
					this.instanceData[o] = QUAD_POSITIONS[v * 2];
					this.instanceData[o + 1] = QUAD_POSITIONS[v * 2 + 1];
					this.writeImage(o + 2, img, x, y);
				}
			}
			this.gl.bindBuffer(this.gl.ARRAY_BUFFER, this.instanceBuffer);
			this.gl.bufferSubData(this.gl.ARRAY_BUFFER, 0, this.instanceData.subarray(0, page.length * this.instanceStride));
			this.gl.bindTexture(this.gl.TEXTURE_2D, this.atlasPages[pageIndex]);
			this.gl.uniform2f(this.u_atlasSize, this.atlasSize, this.atlasSize);
			if (this.instancedArraysExt) this.instancedArraysExt.drawArraysInstancedANGLE(this.gl.TRIANGLES, 0, 6, page.length);
			else this.gl.drawArrays(this.gl.TRIANGLES, 0, page.length * 6);
		}
		this.gl.flush();
	}
	destroy() {
		this.ctrl.abort();
		if (!this.gl) return;
		for (const page of this.atlasPages) this.gl.deleteTexture(page);
		this.atlasPages = [];
		this.uploadCache.clear();
		this.gl.deleteBuffer(this.quadPosBuffer);
		this.gl.deleteBuffer(this.instanceBuffer);
		this.gl.deleteProgram(this.program);
		this.gl.getExtension("WEBGL_lose_context")?.loseContext();
		this.quadPosBuffer = this.instanceBuffer = this.program = this.gl = this.copyData = null;
	}
};

// node_modules/jassub/dist/worker/renderers/webgl2-renderer.js
const VERTEX_SHADER = `#version 300 es
precision highp float;

const vec2 QUAD_POSITIONS[6] = vec2[6](
  vec2(0.0, 0.0),
  vec2(1.0, 0.0),
  vec2(0.0, 1.0),
  vec2(1.0, 0.0),
  vec2(1.0, 1.0),
  vec2(0.0, 1.0)
);

uniform vec2 u_resolution;

// Instance attributes
in vec4 a_destRect;  // x, y, w, h
in vec2 a_srcXY;     // atlas x, y
in vec4 a_color;     // r, g, b, a
in float a_layer;    // atlas layer

flat out vec2 v_destXY;
flat out vec4 v_color;
flat out vec2 v_texSize;
flat out vec2 v_srcXY;
flat out float v_layer;

void main() {
  vec2 quadPos = QUAD_POSITIONS[gl_VertexID];
  vec2 pixelPos = a_destRect.xy + quadPos * a_destRect.zw;
  vec2 clipPos = (pixelPos / u_resolution) * 2.0 - 1.0;
  clipPos.y = -clipPos.y;

  gl_Position = vec4(clipPos, 0.0, 1.0);
  v_destXY = a_destRect.xy;
  v_color = a_color;
  v_texSize = a_destRect.zw;
  v_srcXY = a_srcXY;
  v_layer = a_layer;
}
`;
const FRAGMENT_SHADER = `#version 300 es
precision highp float;
precision highp sampler2DArray;

uniform sampler2DArray u_atlas;
uniform mat3 u_colorMatrix;
uniform vec3 u_colorOffset;
uniform vec2 u_resolution;

flat in vec2 v_destXY;
flat in vec4 v_color;
flat in vec2 v_texSize;
flat in vec2 v_srcXY;
flat in float v_layer;

out vec4 fragColor;

void main() {
  // Flip Y: WebGL's gl_FragCoord.y is 0 at bottom, but destXY.y is from top
  vec2 fragPos = vec2(gl_FragCoord.x, u_resolution.y - gl_FragCoord.y);

  // Calculate local position within the quad (screen coords)
  vec2 localPos = fragPos - v_destXY;

  // Convert to integer texel coordinates for texelFetch
  ivec2 texCoord = ivec2(floor(localPos));

  // Bounds check (prevents out-of-bounds access)
  ivec2 texSizeI = ivec2(v_texSize);
  if (texCoord.x < 0 || texCoord.y < 0 || texCoord.x >= texSizeI.x || texCoord.y >= texSizeI.y) {
    discard;
  }

  // texelFetch: integer coords, no interpolation, no precision issues
  float mask = texelFetch(u_atlas, ivec3(ivec2(v_srcXY) + texCoord, int(v_layer)), 0).r;

  // Convert to the color space of the video (identity if no conversion needed)
  vec3 correctedColor = clamp(u_colorMatrix * v_color.rgb + u_colorOffset, 0.0, 1.0);

  // libass color alpha: 0 = opaque, 255 = transparent (inverted)
  float colorAlpha = 1.0 - v_color.a;

  // Final alpha = colorAlpha * mask
  float a = colorAlpha * mask;

  // Premultiplied alpha output
  fragColor = vec4(correctedColor * a, a);
}
`;
const ATLAS_PADDING = 1;
const INITIAL_INSTANCES = 256;
const INSTANCE_STRIDE = 32;
const ATLAS_ROUND = 64;
const ATLAS_TARGET_LAYERS = 8;
const ATLAS_AREA_SIZE_CAP = 1024;
var WebGL2Renderer = class extends WebGLRendererBase {
	vao;
	u_atlas = null;
	instanceBuffer;
	instanceData;
	instanceFloats;
	instanceBytes;
	instanceCapacity = 0;
	atlas = null;
	atlasFullAt = 0;
	maxTextureSize = 0;
	maxArrayTextureLayers = 0;
	uploadCache = /* @__PURE__ */ new Map();
	_createInstanceData() {
		this.instanceData = /* @__PURE__ */ new ArrayBuffer(this.instanceCapacity * INSTANCE_STRIDE);
		this.instanceFloats = new Float32Array(this.instanceData);
		this.instanceBytes = new Uint8Array(this.instanceData);
	}
	ensureInstanceCapacity(count) {
		if (count <= this.instanceCapacity) return;
		this.instanceCapacity = Math.max(count, this.instanceCapacity * 2, INITIAL_INSTANCES);
		this._createInstanceData();
		this.gl.bindBuffer(this.gl.ARRAY_BUFFER, this.instanceBuffer);
		this.gl.bufferData(this.gl.ARRAY_BUFFER, this.instanceCapacity * INSTANCE_STRIDE, this.gl.DYNAMIC_DRAW);
	}
	constructor(canvas) {
		super(canvas);
		try {
			this._initGL();
		} catch (e) {
			this.destroy();
			throw e;
		}
	}
	_initGL() {
		const gl = this.canvas.getContext("webgl2", {
			alpha: true,
			premultipliedAlpha: true,
			antialias: false,
			depth: false,
			preserveDrawingBuffer: false,
			stencil: false,
			desynchronized: false,
			powerPreference: "default"
		});
		if (!gl) throw new Error("Could not get WebGL2 context");
		this.gl = gl;
		this.maxTextureSize = this.gl.getParameter(this.gl.MAX_TEXTURE_SIZE);
		this.maxArrayTextureLayers = this.gl.getParameter(this.gl.MAX_ARRAY_TEXTURE_LAYERS);
		this.atlas = null;
		this.uploadCache.clear();
		this.createProgram(VERTEX_SHADER, FRAGMENT_SHADER);
		this.u_resolution = this.gl.getUniformLocation(this.program, "u_resolution");
		this.u_atlas = this.gl.getUniformLocation(this.program, "u_atlas");
		this.u_colorMatrix = this.gl.getUniformLocation(this.program, "u_colorMatrix");
		this.u_colorOffset = this.gl.getUniformLocation(this.program, "u_colorOffset");
		this.instanceBuffer = this.gl.createBuffer();
		this.instanceCapacity = 0;
		this.ensureInstanceCapacity(INITIAL_INSTANCES);
		this.vao = this.gl.createVertexArray();
		this.gl.bindVertexArray(this.vao);
		const destRectLoc = this.gl.getAttribLocation(this.program, "a_destRect");
		this.gl.enableVertexAttribArray(destRectLoc);
		this.gl.vertexAttribPointer(destRectLoc, 4, this.gl.FLOAT, false, INSTANCE_STRIDE, 0);
		this.gl.vertexAttribDivisor(destRectLoc, 1);
		const srcXYLoc = this.gl.getAttribLocation(this.program, "a_srcXY");
		this.gl.enableVertexAttribArray(srcXYLoc);
		this.gl.vertexAttribPointer(srcXYLoc, 2, this.gl.FLOAT, false, INSTANCE_STRIDE, 16);
		this.gl.vertexAttribDivisor(srcXYLoc, 1);
		const colorLoc = this.gl.getAttribLocation(this.program, "a_color");
		this.gl.enableVertexAttribArray(colorLoc);
		this.gl.vertexAttribPointer(colorLoc, 4, this.gl.UNSIGNED_BYTE, true, INSTANCE_STRIDE, 24);
		this.gl.vertexAttribDivisor(colorLoc, 1);
		const layerLoc = this.gl.getAttribLocation(this.program, "a_layer");
		this.gl.enableVertexAttribArray(layerLoc);
		this.gl.vertexAttribPointer(layerLoc, 1, this.gl.FLOAT, false, INSTANCE_STRIDE, 28);
		this.gl.vertexAttribDivisor(layerLoc, 1);
		this.applyCommonState(this.u_atlas);
	}
	createAtlasTexture(size, depth) {
		if (this.atlas) this.gl.deleteTexture(this.atlas.texture);
		const texture = this.gl.createTexture();
		this.gl.bindTexture(this.gl.TEXTURE_2D_ARRAY, texture);
		this.gl.texImage3D(this.gl.TEXTURE_2D_ARRAY, 0, this.gl.R8, size, size, depth, 0, this.gl.RED, this.gl.UNSIGNED_BYTE, null);
		this.gl.texParameteri(this.gl.TEXTURE_2D_ARRAY, this.gl.TEXTURE_MIN_FILTER, this.gl.NEAREST);
		this.gl.texParameteri(this.gl.TEXTURE_2D_ARRAY, this.gl.TEXTURE_MAG_FILTER, this.gl.NEAREST);
		this.gl.texParameteri(this.gl.TEXTURE_2D_ARRAY, this.gl.TEXTURE_WRAP_S, this.gl.CLAMP_TO_EDGE);
		this.gl.texParameteri(this.gl.TEXTURE_2D_ARRAY, this.gl.TEXTURE_WRAP_T, this.gl.CLAMP_TO_EDGE);
		this.gl.texParameteri(this.gl.TEXTURE_2D_ARRAY, this.gl.TEXTURE_MAX_LEVEL, 0);
		this.atlas = {
			texture,
			size,
			depth
		};
	}
	render(images, heap) {
		if (!this.gl || !this.beginFrame(images)) return;
		let maxDimension = 0;
		let totalArea = 0;
		const items = [];
		for (const img of images) {
			if (img.w > this.maxTextureSize || img.h > this.maxTextureSize) continue;
			items.push({
				img,
				x: 0,
				y: 0,
				layer: 0,
				sourceKey: img.cache_id && `${img.cache_id}:${img.bitmap}:${img.w}:${img.h}:${img.stride}`
			});
			maxDimension = Math.max(maxDimension, img.w, img.h);
			totalArea += img.w * img.h;
		}
		if (items.length === 0) {
			this.gl.flush();
			return;
		}
		const areaSize = Math.min(ATLAS_AREA_SIZE_CAP, Math.sqrt(totalArea / ATLAS_TARGET_LAYERS));
		const initialSize = Math.min(this.maxTextureSize, Math.ceil(Math.max(maxDimension, areaSize) / ATLAS_ROUND) * ATLAS_ROUND);
		let size = Math.max(this.atlas?.size ?? 0, initialSize);
		const maxLayers = this.maxArrayTextureLayers || 256;
		const ordered = [...items].sort((a, b) => b.img.h - a.img.h);
		let pageCount = this.packAtlas(ordered, size, ATLAS_PADDING, true);
		while (pageCount > maxLayers && size < this.maxTextureSize) {
			size = Math.min(this.maxTextureSize, size * 2);
			pageCount = this.packAtlas(ordered, size, ATLAS_PADDING, true);
		}
		const maxBytes = 128 * this.canvas.width * this.canvas.height;
		if (pageCount > maxLayers || pageCount > 1 && size * size * pageCount > maxBytes) {
			console.warn("JASSUB: frame exceeds texture array capacity");
			this.gl.flush();
			return;
		}
		this.gl.finish();
		const oldCache = this.uploadCache;
		const now = performance.now();
		const grow = !this.atlas || this.atlas.size < size || this.atlas.depth < pageCount;
		const shrink = !grow && pageCount < this.atlas.depth && now - this.atlasFullAt > 2e4;
		if (grow || shrink) {
			this.createAtlasTexture(size, pageCount);
			oldCache.clear();
		}
		if (pageCount === this.atlas.depth) this.atlasFullAt = now;
		this.ensureInstanceCapacity(items.length);
		this.uploadCache = /* @__PURE__ */ new Map();
		let instanceCount = 0;
		for (const { img, x, y, layer, sourceKey } of items) {
			let cached = false;
			if (sourceKey) {
				const position = atlasPosition(x, y, layer);
				cached = oldCache.get(sourceKey) === position || this.uploadCache.get(sourceKey) === position;
				this.uploadCache.set(sourceKey, position);
			}
			if (!cached) {
				this.gl.pixelStorei(this.gl.UNPACK_ROW_LENGTH, img.stride);
				this.gl.texSubImage3D(this.gl.TEXTURE_2D_ARRAY, 0, x, y, layer, img.w, img.h, 1, this.gl.RED, this.gl.UNSIGNED_BYTE, heap, img.bitmap);
			}
			const f = instanceCount * 8;
			this.instanceFloats[f] = img.dst_x;
			this.instanceFloats[f + 1] = img.dst_y;
			this.instanceFloats[f + 2] = img.w;
			this.instanceFloats[f + 3] = img.h;
			this.instanceFloats[f + 4] = x;
			this.instanceFloats[f + 5] = y;
			this.instanceFloats[f + 7] = layer;
			const b = instanceCount * INSTANCE_STRIDE + 24;
			this.instanceBytes[b] = img.color >>> 24 & 255;
			this.instanceBytes[b + 1] = img.color >>> 16 & 255;
			this.instanceBytes[b + 2] = img.color >>> 8 & 255;
			this.instanceBytes[b + 3] = img.color & 255;
			instanceCount++;
		}
		this.gl.pixelStorei(this.gl.UNPACK_ROW_LENGTH, 0);
		if (instanceCount !== 0) {
			this.gl.bindBuffer(this.gl.ARRAY_BUFFER, this.instanceBuffer);
			this.gl.bufferSubData(this.gl.ARRAY_BUFFER, 0, this.instanceBytes, 0, instanceCount * INSTANCE_STRIDE);
			this.gl.drawArraysInstanced(this.gl.TRIANGLES, 0, 6, instanceCount);
		}
		this.gl.flush();
	}
	destroy() {
		this.ctrl.abort();
		this.uploadCache.clear();
		if (!this.gl) return;
		if (this.atlas) this.gl.deleteTexture(this.atlas.texture);
		this.gl.deleteBuffer(this.instanceBuffer);
		this.gl.deleteVertexArray(this.vao);
		this.gl.deleteProgram(this.program);
		this.gl.getExtension("WEBGL_lose_context")?.loseContext();
		this.instanceBuffer = this.vao = this.program = this.gl = this.atlas = null;
	}
};

// node_modules/jassub/dist/worker/util.js
const WEIGHT_MAP = [
	"thin",
	"extralight",
	"light",
	"regular",
	"medium",
	"semibold",
	"bold",
	"extrabold",
	"black",
	"ultrablack"
];
async function fetchok(url) {
	const res = await fetch(url);
	if (!res.ok) throw new Error(`JASSUB: failed to fetch ${url}: HTTP ${res.status}`);
	return res;
}
async function fetchtext(url) {
	return await (await fetchok(url)).text();
}
const THREAD_COUNT = self.crossOriginIsolated ? Math.min(Math.max(1, navigator.hardwareConcurrency - 2), 8) : 1;

// node_modules/jassub/dist/worker/worker.js
var __rewriteRelativeImportExtension = void 0 && (void 0).__rewriteRelativeImportExtension || function(path, preserveJsx) {
	if (typeof path === "string" && /^\.\.?\//.test(path)) return path.replace(/\.(tsx)$|((?:\.d)?)((?:\.[^./]+?)?)\.([cm]?)ts$/i, function(m, tsx, d, ext, cm) {
		return tsx ? preserveJsx ? ".jsx" : ".js" : d && (!ext || !cm) ? m : d + ext + "." + cm.toLowerCase() + "js";
	});
	return path;
};
const constructor = Symbol.for("constructor");
function readImages(view) {
	const images = [];
	for (let i = 0; i < view.length; i += 8) images.push({
		w: view[i],
		h: view[i + 1],
		dst_x: view[i + 2],
		dst_y: view[i + 3],
		bitmap: view[i + 4] >>> 0,
		color: view[i + 5] >>> 0,
		stride: view[i + 6],
		cache_id: view[i + 7] >>> 0
	});
	return images;
}
function renderError(e) {
	if (e instanceof Error) return e;
	if (e === "unwind") return /* @__PURE__ */ new Error("JASSUB: a render thread crashed, the WASM heap probably could not grow");
	if (!e) return /* @__PURE__ */ new Error("JASSUB: rendering aborted, the WASM heap probably could not grow");
	return /* @__PURE__ */ new Error(`JASSUB: rendering failed: ${JSON.stringify(e)}`);
}
const NO_TRACK = "JASSUB: no track is loaded";
const INVALID_TRACK = "JASSUB: libass rejected the subtitle content, it is not a valid SSA/ASS track";
const WEIGHT_SUFFIX = new RegExp(`^(.+)\\s+(${WEIGHT_MAP.join("|")})$`);
var ASSRenderer = class {
	_wasm;
	_videoColorSpace;
	_malloc;
	_gpurender;
	debug = false;
	constructor(...args) {
		return this[constructor](...args);
	}
	async [constructor](data, getFont, ctrl) {
		this._availableFonts = Object.fromEntries(Object.entries(data.availableFonts).map(([k, v]) => [k.trim().toLowerCase(), v]));
		this.debug = data.debug;
		this.queryFonts = data.queryFonts;
		this._getFont = getFont;
		this._defaultFont = data.defaultFont.trim().toLowerCase();
		const _fetch = globalThis.fetch;
		globalThis.fetch = (_) => _fetch(data.wasmUrl);
		this._gpurender = WebGL2Renderer.isSupported(ctrl) ?? WebGL1Renderer.isSupported(ctrl) ?? new Canvas2DRenderer(ctrl);
		ctrl.addEventListener("webglcontextrestored", () => {
			if (this._lastDrawTime) this._draw(this._lastDrawTime, true);
		});
		this._loadedInitialFonts = !data.fonts.length;
		const { default: WASM } = await import(__rewriteRelativeImportExtension(
			/* @vite-ignore */
			/* webpackIgnore: true */
			data.wasmWorkerUrl
		));
		const { _malloc, JASSUB } = await WASM({
			__url: data.wasmUrl,
			__workerUrl: data.wasmWorkerUrl,
			__poolSize: THREAD_COUNT > 1 ? THREAD_COUNT : 0,
			__out: (log) => this._log(log)
		});
		globalThis.fetch = _fetch;
		this._malloc = _malloc;
		this._wasm = new JASSUB(data.width, data.height, this._defaultFont);
		this._wasm.setThreads(THREAD_COUNT);
		if (!this._loadedInitialFonts) await this._loadInitialFonts(data.fonts);
		if (!this._wasm.createTrackMem(data.subContent ?? await fetchtext(data.subUrl))) throw new Error(INVALID_TRACK);
		if (data.libassMemoryLimit > 0 || data.libassGlyphLimit > 0) this._wasm.setMemoryLimits(data.libassGlyphLimit || 0, data.libassMemoryLimit || 0);
		this._checkColorSpace();
		return this;
	}
	processData(events) {
		if (!this._wasm.processData(events)) throw new Error(NO_TRACK);
	}
	processChunk(data, timecode, duration) {
		if (!this._wasm.processChunk(data, timecode, duration)) throw new Error(NO_TRACK);
	}
	pruneEvents(deadline) {
		if (!this._wasm.pruneEvents(deadline)) throw new Error(NO_TRACK);
	}
	_pruneDelay = -1;
	configurePrune(delay) {
		this._pruneDelay = delay;
		this._wasm.configurePrune(delay);
	}
	removeAllEvents() {
		if (!this._wasm.removeAllEvents()) throw new Error(NO_TRACK);
	}
	createEvent(event) {
		if (!this._wasm.createEvent(event)) throw new Error(NO_TRACK);
	}
	getEvents() {
		return this._wasm.getEvents();
	}
	setEvent(event, index) {
		if (!this._wasm.setEvent(index, event)) throw new RangeError(`JASSUB: no event at index ${index}`);
	}
	removeEvent(index) {
		if (!this._wasm.removeEvent(index)) throw new RangeError(`JASSUB: no event at index ${index}`);
	}
	createStyle(style) {
		if (!this._wasm.createStyle(style)) throw new Error(NO_TRACK);
	}
	getStyles() {
		return this._wasm.getStyles();
	}
	setStyle(style, index) {
		if (!this._wasm.setStyle(index, style)) throw new RangeError(`JASSUB: no style at index ${index}`);
	}
	removeStyle(index) {
		if (!this._wasm.removeStyle(index)) throw new RangeError(`JASSUB: no style at index ${index}`);
	}
	styleOverride(style) {
		this._wasm.styleOverride(style);
	}
	disableStyleOverride() {
		this._wasm.disableStyleOverride();
	}
	setTrack(content) {
		if (!this._wasm.createTrackMem(content)) throw new Error(INVALID_TRACK);
		this._wasm.configurePrune(this._pruneDelay);
		this._checkColorSpace();
	}
	freeTrack() {
		this._wasm.removeTrack();
	}
	async setTrackByUrl(url) {
		this.setTrack(await fetchtext(url));
	}
	_checkColorSpace() {
		const subtitle = LIBASS_YCBCR_MATRIX[this._wasm.trackColorSpace];
		this._gpurender.setColorConversion(new Float32Array((subtitle && this._videoColorSpace && COLOR_CONVERSIONS[subtitle][this._videoColorSpace]) ?? IDENTITY_MATRIX));
		if (this._lastDrawTime) this._draw(this._lastDrawTime, true);
	}
	_defaultFont;
	setDefaultFont(fontName) {
		this._defaultFont = fontName.trim().toLowerCase();
		this._wasm.setDefaultFont(this._defaultFont);
	}
	async _log(log) {
		console.debug(log);
		const match = log.match(/JASSUB: fontselect:[^(]+: \(([^,]*), (\d{1,4}), \d+\)/);
		if (match && !await this._findAvailableFont(match[1].trim().toLowerCase(), WEIGHT_MAP[Math.ceil(parseInt(match[2]) / 100) - 1])) await this._findAvailableFont(this._defaultFont);
	}
	async addFonts(fontOrURLs) {
		if (!fontOrURLs.length) return false;
		const strings = [];
		const uint8s = [];
		for (const fontOrURL of fontOrURLs) if (typeof fontOrURL === "string") strings.push(fontOrURL);
		else uint8s.push(fontOrURL);
		if (uint8s.length) this._allocFonts(uint8s);
		const results = await Promise.allSettled(strings.map((url) => this._asyncWrite(url)));
		for (const result of results) if (result.status === "rejected") console.warn("JASSUB: failed to load font", result.reason);
		return true;
	}
	_loadedInitialFonts = false;
	async _loadInitialFonts(fontOrURLs) {
		await this.addFonts(fontOrURLs);
		this._loadedInitialFonts = true;
		this._wasm.reloadFonts();
	}
	_getFont;
	_availableFonts = {};
	_checkedFonts = /* @__PURE__ */ new Set();
	async _findAvailableFont(fontName, weight) {
		if (!this._loadedInitialFonts) return;
		const match = fontName.match(WEIGHT_SUFFIX);
		if (match) {
			fontName = match[1];
			weight = match[2];
		}
		weight ??= "regular";
		const key = fontName + " " + weight;
		if (this._checkedFonts.has(key)) return;
		this._checkedFonts.add(key);
		try {
			const font = this._availableFonts[key] ?? this._availableFonts[fontName] ?? await this._queryLocalFont(fontName, weight) ?? await this._queryRemoteFont([key, fontName]);
			if (font) return await this.addFonts([font]);
		} catch (e) {
			console.warn("Error querying font", fontName, weight, e);
		}
	}
	queryFonts;
	async _queryLocalFont(fontName, weight) {
		if (!this.queryFonts) return;
		return await this._getFont(fontName, weight);
	}
	async _queryRemoteFont(postscriptNames) {}
	async _asyncWrite(font) {
		const res = await fetchok(font);
		this._allocFonts([new Uint8Array(await res.arrayBuffer())]);
	}
	_fontId = 0;
	_allocFonts(uint8s) {
		for (const uint8 of uint8s) {
			const ptr = this._malloc(uint8.byteLength) >>> 0;
			self.HEAPU8RAW.set(uint8, ptr);
			this._wasm.addFont("font-" + this._fontId++, ptr, uint8.byteLength);
		}
		this._wasm.reloadFonts();
	}
	_resizeCanvas(width, height, videoWidth, videoHeight) {
		this._wasm.resizeCanvas(width, height, videoWidth, videoHeight);
		this._gpurender.resizeCanvas(width, height);
	}
	async [finalizer]() {
		this._wasm.quitLibrary();
		this._gpurender.destroy();
		this._wasm = null;
		this._gpurender = null;
		this._availableFonts = {};
	}
	_lastDrawTime;
	_draw(time, repaint = false) {
		this._lastDrawTime = time;
		try {
			const view = this._wasm.rawRender(time, Number(repaint));
			if (!view) return;
			this._gpurender.render(readImages(view), self.HEAPU8RAW);
		} catch (e) {
			throw renderError(e);
		}
	}
	_drawCapture(time) {
		const view = this._wasm.rawRender(time, 1);
		this._gpurender.render(view ? readImages(view) : [], self.HEAPU8RAW);
		const canvas = this._gpurender.canvas;
		if (!canvas) return;
		const { width, height } = canvas;
		const ctx = new OffscreenCanvas(width, height).getContext("2d");
		if (!ctx) return;
		ctx.drawImage(canvas, 0, 0);
		return {
			data: ctx.getImageData(0, 0, width, height).data,
			width,
			height
		};
	}
	_setColorSpace(matrix, fullRange) {
		this._videoColorSpace = matrix && matrix !== "rgb" ? `${WEB_MATRIX_COEFFICIENTS[matrix]} ${fullRange ? "PC" : "TV"}` : void 0;
		this._checkColorSpace();
	}
};
if (self.name === "jassub-worker") expose(ASSRenderer);

export { ASSRenderer };
