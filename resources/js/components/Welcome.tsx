
import { useState } from 'react';

export default function Welcome() {
    const [count, setCount] = useState(0);

    return (
        <div className="rounded-xl bg-white p-8 shadow-sm">
            <h1 className="text-3xl font-bold text-gray-900">
                SanCore POS
            </h1>

            <p className="mt-2 text-gray-500">
                System initialization successful.
            </p>

            <button
                onClick={() => setCount(count + 1)}
                className="mt-6 rounded-lg bg-primary
                           px-5 py-3 text-white
                           hover:bg-primary-dark"
            >
                React Test: {count}
            </button>
        </div>
    );
}
