// Compiles a dart2wasm-generated main module from `source` which can then
// instantiatable via the `instantiate` method.
//
// `source` needs to be a `Response` object (or promise thereof) e.g. created
// via the `fetch()` JS API.
export async function compileStreaming(source) {
  const builtins = {builtins: ['js-string']};
  return new CompiledApp(
      await WebAssembly.compileStreaming(source, builtins), builtins);
}

// Compiles a dart2wasm-generated wasm modules from `bytes` which is then
// instantiatable via the `instantiate` method.
export async function compile(bytes) {
  const builtins = {builtins: ['js-string']};
  return new CompiledApp(await WebAssembly.compile(bytes, builtins), builtins);
}

// DEPRECATED: Please use `compile` or `compileStreaming` to get a compiled app,
// use `instantiate` method to get an instantiated app and then call
// `invokeMain` to invoke the main function.
export async function instantiate(modulePromise, importObjectPromise) {
  var moduleOrCompiledApp = await modulePromise;
  if (!(moduleOrCompiledApp instanceof CompiledApp)) {
    moduleOrCompiledApp = new CompiledApp(moduleOrCompiledApp);
  }
  const instantiatedApp = await moduleOrCompiledApp.instantiate(await importObjectPromise);
  return instantiatedApp.instantiatedModule;
}

// DEPRECATED: Please use `compile` or `compileStreaming` to get a compiled app,
// use `instantiate` method to get an instantiated app and then call
// `invokeMain` to invoke the main function.
export const invoke = (moduleInstance, ...args) => {
  moduleInstance.exports.$invokeMain(args);
}

class CompiledApp {
  constructor(module, builtins) {
    this.module = module;
    this.builtins = builtins;
  }

  // The second argument is an options object containing:
  // `loadDeferredModules` is a JS function that takes an array of module names
  //   matching wasm files produced by the dart2wasm compiler. It also takes a
  //   callback that should be invoked for each loaded module with 2 arugments:
  //   (1) the module name, (2) the loaded module in a format supported by
  //   `WebAssembly.compile` or `WebAssembly.compileStreaming`. The callback
  //   returns a Promise that resolves when the module is instantiated.
  //   loadDeferredModules should return a Promise that resolves when all the
  //   modules have been loaded and the callback promises have resolved.
  // `loadDeferredId` is a JS function that takes load ID produced by the
  //   compiler when the `load-ids` option is passed. Each load ID maps to one
  //   or more wasm files as specified in the emitted JSON file. It also takes a
  //   callback that should be invoked for each loaded module with 2 arugments:
  //   (1) the module name, (2) the loaded module in a format supported by
  //   `WebAssembly.compile` or `WebAssembly.compileStreaming`. The callback
  //   returns a Promise that resolves when the module is instantiated.
  //   loadDeferredModules should return a Promise that resolves when all the
  //   modules have been loaded and the callback promises have resolved.
  // `loadDynamicModule` is a JS function that takes two string names matching,
  //   in order, a wasm file produced by the dart2wasm compiler during dynamic
  //   module compilation and a corresponding js file produced by the same
  //   compilation. It also takes a callback that should be invoked with the
  //   loaded module in a format supported by `WebAssembly.compile` or
  //   `WebAssembly.compileStreaming` and the result of using the JS 'import'
  //   API on the js file path. It should return a Promise that resolves when
  //   all the modules have been loaded and the callback promises have resolved.
  async instantiate(additionalImports,
      {loadDeferredModules, loadDynamicModule, loadDeferredId} = {}) {
    let dartInstance;

    // Prints to the console
    function printToConsole(value) {
      if (typeof dartPrint == "function") {
        dartPrint(value);
        return;
      }
      if (typeof console == "object" && typeof console.log != "undefined") {
        console.log(value);
        return;
      }
      if (typeof print == "function") {
        print(value);
        return;
      }

      throw "Unable to print message: " + value;
    }

    // A special symbol attached to functions that wrap Dart functions.
    const jsWrappedDartFunctionSymbol = Symbol("JSWrappedDartFunction");

    function finalizeWrapper(dartFunction, wrapped) {
      wrapped.dartFunction = dartFunction;
      wrapped[jsWrappedDartFunctionSymbol] = true;
      return wrapped;
    }

    // Imports
    const dart2wasm = {
            _4: (s) => +s,
      _5: Date.now,
      _7: s => new Date(s * 1000).getTimezoneOffset() * 60,
      _8: s => {
        if (!/^\s*[+-]?(?:Infinity|NaN|(?:\.\d+|\d+(?:\.\d*)?)(?:[eE][+-]?\d+)?)\s*$/.test(s)) {
          return NaN;
        }
        return parseFloat(s);
      },
      _12: () => {
        // On browsers return `globalThis.location.href`
        if (globalThis.location != null) {
          return globalThis.location.href;
        }
        return null;
      },
      _29: s => JSON.stringify(s),
      _30: s => printToConsole(s),
      _31: o => {
        if (o === null || o === undefined) return 0;
        if (typeof(o) === 'string') return 1;
        return 2;
      },
      _32: (o, p, r) => o.replaceAll(p, () => r),
      _34: Function.prototype.call.bind(String.prototype.toLowerCase),
      _35: s => s.toUpperCase(),
      _36: s => s.trim(),
      _37: s => s.trimLeft(),
      _38: s => s.trimRight(),
      _39: (string, times) => string.repeat(times),
      _40: Function.prototype.call.bind(String.prototype.indexOf),
      _41: (s, p, i) => s.lastIndexOf(p, i),
      _42: (string, token) => string.split(token),
      _43: Object.is,
      _48: (o, c) => o instanceof c,
      _104: x0 => new Array(x0),
      _106: x0 => x0.length,
      _108: (x0,x1) => x0[x1],
      _109: (x0,x1,x2) => { x0[x1] = x2 },
      _113: (x0,x1,x2) => new DataView(x0,x1,x2),
      _115: x0 => new Int8Array(x0),
      _116: (x0,x1,x2) => new Uint8Array(x0,x1,x2),
      _117: x0 => new Uint8Array(x0),
      _119: x0 => new Uint8ClampedArray(x0),
      _121: x0 => new Int16Array(x0),
      _123: x0 => new Uint16Array(x0),
      _125: x0 => new Int32Array(x0),
      _127: x0 => new Uint32Array(x0),
      _129: x0 => new Float32Array(x0),
      _131: x0 => new Float64Array(x0),
      _156: x0 => x0.random(),
      _159: () => globalThis.Math,
      _172: (ms, c) =>
      setTimeout(() => dartInstance.exports.$invokeCallback(c),ms),
      _176: (c) =>
      queueMicrotask(() => dartInstance.exports.$invokeCallback(c)),
      _178: () => new Error().stack,
      _179: (exn) => {
        let stackString = exn.toString();
        let frames = stackString.split('\n');
        let drop = 4;
        if (frames[0].startsWith('Error')) {
            drop += 1;
        }
        return frames.slice(drop).join('\n');
      },
      _180: (s, m) => {
        try {
          return new RegExp(s, m);
        } catch (e) {
          return String(e);
        }
      },
      _181: (x0,x1) => x0.exec(x1),
      _182: (x0,x1) => x0.test(x1),
      _185: o => o === undefined,
      _187: o => typeof o === 'function' && o[jsWrappedDartFunctionSymbol] === true,
      _190: o => o instanceof RegExp,
      _191: (l, r) => l === r,
      _192: o => o,
      _193: o => {
        if (o === undefined || o === null) return 0;
        if (typeof o === 'number') return 1;
        return 2;
      },
      _194: o => o,
      _195: o => {
        if (o === undefined || o === null) return 0;
        if (typeof o === 'boolean') return 1;
        return 2;
      },
      _196: o => o,
      _197: b => !!b,
      _198: o => o.length,
      _200: (o, i) => o[i],
      _201: f => f.dartFunction,
      _202: () => ({}),
      _203: () => [],
      _205: () => globalThis,
      _208: (o, p) => o[p],
      _209: (o, p, v) => o[p] = v,
      _212: o => String(o),
      _213: (p, s, f) => p.then(s, (e) => f(e, e === undefined)),
      _214: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._214(f,arguments.length,x0) }),
      _215: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._215(f,arguments.length,x0,x1) }),
      _216: o => {
        if (o === undefined) return 1;
        var type = typeof o;
        if (type === 'boolean') return 2;
        if (type === 'number') return 3;
        if (type === 'string') return 4;
        if (o instanceof Array) return 5;
        if (ArrayBuffer.isView(o)) {
          if (o instanceof Int8Array) return 6;
          if (o instanceof Uint8Array) return 7;
          if (o instanceof Uint8ClampedArray) return 8;
          if (o instanceof Int16Array) return 9;
          if (o instanceof Uint16Array) return 10;
          if (o instanceof Int32Array) return 11;
          if (o instanceof Uint32Array) return 12;
          if (o instanceof Float32Array) return 13;
          if (o instanceof Float64Array) return 14;
          if (o instanceof DataView) return 15;
        }
        if (o instanceof ArrayBuffer) return 16;
        // Feature check for `SharedArrayBuffer` before doing a type-check.
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
            return 17;
        }
        if (o instanceof Promise) return 18;
        return 19;
      },
      _221: (exn) => {
        if (exn instanceof Error) {
          return exn.stack;
        } else {
          return null;
        }
      },
      _222: (jsArray, jsArrayOffset, wasmArray, wasmArrayOffset, length) => {
        const getValue = dartInstance.exports.$wasmI8ArrayGet;
        for (let i = 0; i < length; i++) {
          jsArray[jsArrayOffset + i] = getValue(wasmArray, wasmArrayOffset + i);
        }
      },
      _232: x0 => new ArrayBuffer(x0),
      _235: x0 => x0.index,
      _237: x0 => x0.flags,
      _238: x0 => x0.multiline,
      _239: x0 => x0.ignoreCase,
      _240: x0 => x0.unicode,
      _241: x0 => x0.dotAll,
      _242: (x0,x1) => { x0.lastIndex = x1 },
      _244: (o, p) => o[p],
      _245: (o, p, v) => o[p] = v,
      _292: (x0,x1) => x0.createElement(x1),
      _293: (x0,x1) => x0.append(x1),
      _294: (x0,x1) => x0.querySelectorAll(x1),
      _295: (x0,x1) => x0.item(x1),
      _296: (x0,x1) => x0.getAttribute(x1),
      _298: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _299: (x0,x1) => x0.closest(x1),
      _300: (x0,x1) => x0.querySelector(x1),
      _301: (x0,x1) => x0.item(x1),
      _303: (x0,x1) => x0.hasAttribute(x1),
      _304: (x0,x1,x2) => x0.prompt(x1,x2),
      _305: (x0,x1) => x0.item(x1),
      _310: (x0,x1) => x0.appendChild(x1),
      _311: x0 => x0.click(),
      _312: x0 => x0.remove(),
      _314: x0 => x0.preventDefault(),
      _315: (x0,x1) => x0.confirm(x1),
      _317: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _323: (x0,x1) => x0.dispatchEvent(x1),
      _329: (x0,x1,x2) => x0.removeEventListener(x1,x2),
      _337: x0 => x0.getBoundingClientRect(),
      _356: x0 => new BroadcastChannel(x0),
      _357: (x0,x1) => x0.getElementById(x1),
      _379: (x0,x1) => x0.getItem(x1),
      _380: (x0,x1,x2) => x0.setItem(x1,x2),
      _382: (x0,x1) => x0.contains(x1),
      _383: (x0,x1) => x0.postMessage(x1),
      _385: (x0,x1) => x0.querySelector(x1),
      _386: (x0,x1) => x0.removeItem(x1),
      _387: (x0,x1) => x0.writeText(x1),
      _388: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._388(f,arguments.length,x0) }),
      _389: x0 => x0.print(),
      _390: () => new XMLHttpRequest(),
      _393: (x0,x1,x2) => x0.setRequestHeader(x1,x2),
      _394: (x0,x1) => x0.send(x1),
      _395: x0 => x0.send(),
      _397: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._397(f,arguments.length,x0) }),
      _399: (x0,x1,x2,x3) => x0.addEventListener(x1,x2,x3),
      _402: x0 => x0.stopPropagation(),
      _411: (x0,x1) => x0.createTextNode(x1),
      _446: (x0,x1) => x0.getContext(x1),
      _597: (x0,x1) => x0.querySelectorAll(x1),
      _606: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._606(f,arguments.length,x0) }),
      _607: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._607(f,arguments.length,x0) }),
      _608: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._608(f,arguments.length,x0) }),
      _609: x0 => ({passive: x0}),
      _610: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._610(f,arguments.length,x0) }),
      _611: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._611(f,arguments.length,x0) }),
      _612: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._612(f,arguments.length,x0) }),
      _613: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._613(f,arguments.length,x0) }),
      _620: (x0,x1) => x0.querySelectorAll(x1),
      _625: (x0,x1) => x0.cloneNode(x1),
      _626: x0 => x0.decode(),
      _627: (x0,x1,x2,x3,x4,x5) => x0.drawImage(x1,x2,x3,x4,x5),
      _628: (x0,x1) => x0.toDataURL(x1),
      _629: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._629(f,arguments.length,x0) }),
      _630: (x0,x1,x2) => x0.open(x1,x2),
      _631: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._631(f,arguments.length,x0) }),
      _632: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._632(f,arguments.length,x0) }),
      _633: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._633(f,arguments.length,x0) }),
      _634: () => new FormData(),
      _635: (x0,x1,x2) => x0.append(x1,x2),
      _636: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._636(f,arguments.length,x0) }),
      _637: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._637(f,arguments.length,x0) }),
      _638: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._638(f,arguments.length,x0) }),
      _642: x0 => new Event(x0),
      _644: o => o instanceof Array,
      _647: (a, l) => a.length = l,
      _650: (a, s) => a.join(s),
      _654: a => a.length,
      _656: (a, i) => a[i],
      _662: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _663: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _664: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _665: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _666: o => o instanceof Uint8ClampedArray,
      _667: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _668: o => o instanceof Uint16Array,
      _669: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _670: o => o instanceof Int16Array,
      _671: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _672: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _673: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _674: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _675: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _678: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _679: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _680: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _681: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _682: (a, i) => a.push(i),
      _683: (t, s) => t.set(s),
      _685: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _687: o => o.buffer,
      _688: o => o.byteOffset,
      _689: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _690: (b, o) => new DataView(b, o),
      _691: (b, o, l) => new DataView(b, o, l),
      _692: Function.prototype.call.bind(DataView.prototype.getUint8),
      _693: Function.prototype.call.bind(DataView.prototype.setUint8),
      _694: Function.prototype.call.bind(DataView.prototype.getInt8),
      _695: Function.prototype.call.bind(DataView.prototype.setInt8),
      _696: Function.prototype.call.bind(DataView.prototype.getUint16),
      _697: Function.prototype.call.bind(DataView.prototype.setUint16),
      _698: Function.prototype.call.bind(DataView.prototype.getInt16),
      _699: Function.prototype.call.bind(DataView.prototype.setInt16),
      _700: Function.prototype.call.bind(DataView.prototype.getUint32),
      _701: Function.prototype.call.bind(DataView.prototype.setUint32),
      _702: Function.prototype.call.bind(DataView.prototype.getInt32),
      _703: Function.prototype.call.bind(DataView.prototype.setInt32),
      _708: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _709: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _710: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _711: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _712: Function.prototype.call.bind(Number.prototype.toString),
      _713: Function.prototype.call.bind(BigInt.prototype.toString),
      _714: Function.prototype.call.bind(Number.prototype.toString),
      _715: (d, digits) => d.toFixed(digits),
      _788: (x0,x1) => { x0.onerror = x1 },
      _790: (x0,x1) => { x0.onload = x1 },
      _792: (x0,x1) => { x0.ontimeout = x1 },
      _802: (x0,x1) => { x0.timeout = x1 },
      _807: x0 => x0.status,
      _812: x0 => x0.responseText,
      _841: x0 => x0.length,
      _855: (x0,x1) => { x0.title = x1 },
      _870: (x0,x1) => { x0.draggable = x1 },
      _886: x0 => x0.style,
      _1139: x0 => x0.content,
      _1245: (x0,x1) => { x0.download = x1 },
      _1270: (x0,x1) => { x0.href = x1 },
      _1317: (x0,x1) => { x0.src = x1 },
      _1798: (x0,x1) => { x0.htmlFor = x1 },
      _1817: x0 => x0.checked,
      _1818: (x0,x1) => { x0.checked = x1 },
      _1824: x0 => x0.files,
      _1842: (x0,x1) => { x0.max = x1 },
      _1846: (x0,x1) => { x0.min = x1 },
      _1852: (x0,x1) => { x0.name = x1 },
      _1856: (x0,x1) => { x0.placeholder = x1 },
      _1857: x0 => x0.readOnly,
      _1858: (x0,x1) => { x0.readOnly = x1 },
      _1860: (x0,x1) => { x0.required = x1 },
      _1866: (x0,x1) => { x0.step = x1 },
      _1868: (x0,x1) => { x0.type = x1 },
      _1871: x0 => x0.value,
      _1872: (x0,x1) => { x0.value = x1 },
      _1906: (x0,x1) => { x0.disabled = x1 },
      _1921: (x0,x1) => { x0.type = x1 },
      _1955: x0 => x0.options,
      _1961: x0 => x0.value,
      _1980: (x0,x1) => { x0.selected = x1 },
      _1982: (x0,x1) => { x0.value = x1 },
      _1984: (x0,x1) => { x0.text = x1 },
      _2014: (x0,x1) => { x0.rows = x1 },
      _2020: x0 => x0.value,
      _2021: (x0,x1) => { x0.value = x1 },
      _2163: x0 => x0.width,
      _2164: (x0,x1) => { x0.width = x1 },
      _2165: x0 => x0.height,
      _2166: (x0,x1) => { x0.height = x1 },
      _2574: () => globalThis.window,
      _2611: x0 => x0.location,
      _2630: x0 => x0.navigator,
      _2894: x0 => x0.localStorage,
      _2902: (x0,x1) => { x0.href = x1 },
      _2903: x0 => x0.origin,
      _2912: x0 => x0.pathname,
      _2996: x0 => x0.clipboard,
      _5118: x0 => x0.target,
      _5166: x0 => x0.length,
      _5168: x0 => x0.length,
      _5208: x0 => x0.parentNode,
      _5217: x0 => x0.textContent,
      _5218: (x0,x1) => { x0.textContent = x1 },
      _5222: () => globalThis.document,
      _5300: x0 => x0.body,
      _5302: x0 => x0.head,
      _5624: x0 => x0.tagName,
      _5626: (x0,x1) => { x0.id = x1 },
      _5628: (x0,x1) => { x0.className = x1 },
      _5629: x0 => x0.classList,
      _5639: x0 => x0.scrollWidth,
      _5640: x0 => x0.scrollHeight,
      _5643: x0 => x0.clientWidth,
      _5644: x0 => x0.clientHeight,
      _5649: x0 => x0.innerHTML,
      _5650: (x0,x1) => { x0.innerHTML = x1 },
      _5651: x0 => x0.outerHTML,
      _5653: x0 => x0.children,
      _5954: x0 => x0.clientX,
      _5955: x0 => x0.clientY,
      _5956: x0 => x0.ctrlKey,
      _5957: x0 => x0.shiftKey,
      _5959: x0 => x0.metaKey,
      _5960: x0 => x0.button,
      _6021: x0 => x0.deltaY,
      _6053: x0 => x0.key,
      _6056: x0 => x0.ctrlKey,
      _6057: x0 => x0.shiftKey,
      _6059: x0 => x0.metaKey,
      _7164: x0 => x0.length,
      _9685: (x0,x1) => { x0.cssText = x1 },
      _9741: (x0,x1) => { x0.background = x1 },
      _9749: (x0,x1) => { x0.backgroundColor = x1 },
      _9991: (x0,x1) => { x0.color = x1 },
      _10063: (x0,x1) => { x0.cursor = x1 },
      _10073: (x0,x1) => { x0.display = x1 },
      _10105: (x0,x1) => { x0.flex = x1 },
      _10149: (x0,x1) => { x0.fontSize = x1 },
      _10237: (x0,x1) => { x0.height = x1 },
      _10293: (x0,x1) => { x0.left = x1 },
      _10323: (x0,x1) => { x0.margin = x1 },
      _10331: (x0,x1) => { x0.marginBottom = x1 },
      _10409: (x0,x1) => { x0.maxWidth = x1 },
      _10419: (x0,x1) => { x0.minWidth = x1 },
      _10455: (x0,x1) => { x0.outline = x1 },
      _10459: (x0,x1) => { x0.outlineOffset = x1 },
      _10563: (x0,x1) => { x0.position = x1 },
      _10855: (x0,x1) => { x0.top = x1 },
      _10883: (x0,x1) => { x0.userSelect = x1 },
      _10901: (x0,x1) => { x0.visibility = x1 },
      _10927: (x0,x1) => { x0.width = x1 },
      _11640: x0 => x0.width,
      _11642: x0 => x0.height,

    };

    const baseImports = {
      dart2wasm: dart2wasm,
      Math: Math,
      Date: Date,
      Object: Object,
      Array: Array,
      Reflect: Reflect,
      WebAssembly: {
        JSTag: WebAssembly.JSTag,
      },
      "": new Proxy({}, { get(_, prop) { return prop; } }),

    };

    const jsStringPolyfill = {
      "charCodeAt": (s, i) => s.charCodeAt(i),
      "compare": (s1, s2) => {
        if (s1 < s2) return -1;
        if (s1 > s2) return 1;
        return 0;
      },
      "concat": (s1, s2) => s1 + s2,
      "equals": (s1, s2) => s1 === s2,
      "fromCharCode": (i) => String.fromCharCode(i),
      "length": (s) => s.length,
      "substring": (s, a, b) => s.substring(a, b),
      "fromCharCodeArray": (a, start, end) => {
        if (end <= start) return '';

        const read = dartInstance.exports.$wasmI16ArrayGet;
        let result = '';
        let index = start;
        const chunkLength = Math.min(end - index, 500);
        let array = new Array(chunkLength);
        while (index < end) {
          const newChunkLength = Math.min(end - index, 500);
          for (let i = 0; i < newChunkLength; i++) {
            array[i] = read(a, index++);
          }
          if (newChunkLength < chunkLength) {
            array = array.slice(0, newChunkLength);
          }
          result += String.fromCharCode(...array);
        }
        return result;
      },
      "intoCharCodeArray": (s, a, start) => {
        if (s === '') return 0;

        const write = dartInstance.exports.$wasmI16ArraySet;
        for (var i = 0; i < s.length; ++i) {
          write(a, start++, s.charCodeAt(i));
        }
        return s.length;
      },
      "test": (s) => typeof s == "string",
    };


    

    dartInstance = await WebAssembly.instantiate(this.module, {
      ...baseImports,
      ...additionalImports,
      
      "wasm:js-string": jsStringPolyfill,
    });
    dartInstance.exports.$setThisModule(dartInstance);

    return new InstantiatedApp(this, dartInstance);
  }
}

class InstantiatedApp {
  constructor(compiledApp, instantiatedModule) {
    this.compiledApp = compiledApp;
    this.instantiatedModule = instantiatedModule;
  }

  // Call the main function with the given arguments.
  invokeMain(...args) {
    this.instantiatedModule.exports.$invokeMain(args);
  }
}
