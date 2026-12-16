// Merging rules joins vendor pseudo-elements into one selector list,
// which browsers drop entirely if they do not know one of them.
export default {
  options: {
    merge: { rules: false },
  },
};
