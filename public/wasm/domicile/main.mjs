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
      _34: Function.prototype.call.bind(String.prototype.toLowerCase),
      _35: s => s.toUpperCase(),
      _36: s => s.trim(),
      _39: (string, times) => string.repeat(times),
      _40: Function.prototype.call.bind(String.prototype.indexOf),
      _41: (s, p, i) => s.lastIndexOf(p, i),
      _42: (string, token) => string.split(token),
      _43: Object.is,
      _104: x0 => new Array(x0),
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
      _237: x0 => x0.flags,
      _244: (o, p) => o[p],
      _245: (o, p, v) => o[p] = v,
      _247: () => new XMLHttpRequest(),
      _250: (x0,x1,x2) => x0.setRequestHeader(x1,x2),
      _251: (x0,x1) => x0.send(x1),
      _252: x0 => x0.send(),
      _253: (x0,x1) => x0.createElement(x1),
      _255: (x0,x1) => x0.querySelector(x1),
      _256: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._256(f,arguments.length,x0) }),
      _258: (x0,x1,x2,x3) => x0.addEventListener(x1,x2,x3),
      _260: x0 => x0.preventDefault(),
      _294: (x0,x1) => x0.getItem(x1),
      _295: (x0,x1,x2) => x0.setItem(x1,x2),
      _297: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _298: (x0,x1) => x0.appendChild(x1),
      _312: (x0,x1) => x0.removeAttribute(x1),
      _315: (x0,x1) => x0.append(x1),
      _329: x0 => x0.remove(),
      _343: (x0,x1) => x0.createTextNode(x1),
      _351: (x0,x1) => x0.querySelectorAll(x1),
      _352: (x0,x1) => x0.item(x1),
      _366: (x0,x1) => x0.getAttribute(x1),
      _414: x0 => new BroadcastChannel(x0),
      _415: (x0,x1) => x0.getElementById(x1),
      _443: (x0,x1) => x0.postMessage(x1),
      _651: (x0,x1) => x0.removeItem(x1),
      _652: (x0,x1,x2) => x0.open(x1,x2),
      _701: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._701(f,arguments.length,x0) }),
      _702: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._702(f,arguments.length,x0) }),
      _703: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._703(f,arguments.length,x0) }),
      _713: o => o instanceof Array,
      _723: a => a.length,
      _725: (a, i) => a[i],
      _731: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _732: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _733: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _734: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _735: o => o instanceof Uint8ClampedArray,
      _736: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _737: o => o instanceof Uint16Array,
      _738: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _739: o => o instanceof Int16Array,
      _740: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _741: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _742: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _743: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _744: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _747: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _748: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _749: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _750: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _751: (a, i) => a.push(i),
      _752: (t, s) => t.set(s),
      _754: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _756: o => o.buffer,
      _757: o => o.byteOffset,
      _758: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _759: (b, o) => new DataView(b, o),
      _760: (b, o, l) => new DataView(b, o, l),
      _761: Function.prototype.call.bind(DataView.prototype.getUint8),
      _762: Function.prototype.call.bind(DataView.prototype.setUint8),
      _763: Function.prototype.call.bind(DataView.prototype.getInt8),
      _764: Function.prototype.call.bind(DataView.prototype.setInt8),
      _765: Function.prototype.call.bind(DataView.prototype.getUint16),
      _766: Function.prototype.call.bind(DataView.prototype.setUint16),
      _767: Function.prototype.call.bind(DataView.prototype.getInt16),
      _768: Function.prototype.call.bind(DataView.prototype.setInt16),
      _769: Function.prototype.call.bind(DataView.prototype.getUint32),
      _770: Function.prototype.call.bind(DataView.prototype.setUint32),
      _771: Function.prototype.call.bind(DataView.prototype.getInt32),
      _772: Function.prototype.call.bind(DataView.prototype.setInt32),
      _777: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _778: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _779: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _780: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _781: Function.prototype.call.bind(Number.prototype.toString),
      _782: Function.prototype.call.bind(BigInt.prototype.toString),
      _783: Function.prototype.call.bind(Number.prototype.toString),
      _819: (x0,x1) => { x0.onerror = x1 },
      _821: (x0,x1) => { x0.onload = x1 },
      _823: (x0,x1) => { x0.ontimeout = x1 },
      _833: (x0,x1) => { x0.timeout = x1 },
      _838: x0 => x0.status,
      _843: x0 => x0.responseText,
      _917: x0 => x0.style,
      _1170: x0 => x0.content,
      _1301: (x0,x1) => { x0.href = x1 },
      _1829: (x0,x1) => { x0.htmlFor = x1 },
      _1883: (x0,x1) => { x0.name = x1 },
      _1891: (x0,x1) => { x0.required = x1 },
      _1899: (x0,x1) => { x0.type = x1 },
      _1902: x0 => x0.value,
      _1903: (x0,x1) => { x0.value = x1 },
      _1937: (x0,x1) => { x0.disabled = x1 },
      _1952: (x0,x1) => { x0.type = x1 },
      _2595: () => globalThis.window,
      _2632: x0 => x0.location,
      _2915: x0 => x0.localStorage,
      _2923: (x0,x1) => { x0.href = x1 },
      _2933: x0 => x0.pathname,
      _5138: x0 => x0.target,
      _5186: x0 => x0.length,
      _5228: x0 => x0.parentNode,
      _5238: (x0,x1) => { x0.textContent = x1 },
      _5242: () => globalThis.document,
      _5320: x0 => x0.body,
      _5646: (x0,x1) => { x0.id = x1 },
      _5648: (x0,x1) => { x0.className = x1 },
      _9706: (x0,x1) => { x0.cssText = x1 },
      _10094: (x0,x1) => { x0.display = x1 },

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
