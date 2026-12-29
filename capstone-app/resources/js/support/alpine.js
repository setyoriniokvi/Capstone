import Alpine from '@alpinejs/csp';

/*
 * Build CSP Alpine tidak mengevaluasi ekspresi bebas, jadi seluruh perilaku
 * didefinisikan di sini lewat Alpine.data dan dipanggil dengan nama.
 */

/*
 * Komponen bersarang: Alpine memanggil method dengan "this" = gabungan scope elemen yang diklik,
 * sehingga tombol di dalam komponen lain (mis. tombol "Registrasi Topik" milik registrationForm yang
 * berada di dalam section x-data="disclosure") mengubah "expanded" milik komponen TERDALAM, bukan
 * pemilik method — tombol beranimasi tetapi modal tidak muncul. Karena itu setiap method dikunci ke
 * scope komponennya sendiri saat init ("this" di init = scope elemen akar komponen, termasuk $root/$refs).
 */
const defineData = Alpine.data.bind(Alpine);
Alpine.data = (name, factory) =>
    defineData(name, (...args) => {
        const data = factory(...args);
        const init = data.init;
        data.init = function () {
            const self = this;
            Object.entries(Object.getOwnPropertyDescriptors(data)).forEach(([key, descriptor]) => {
                if (key !== 'init' && typeof descriptor.value === 'function') {
                    self[key] = descriptor.value.bind(self);
                }
            });
            return init?.call(self);
        };
        return data;
    });

export default Alpine;
